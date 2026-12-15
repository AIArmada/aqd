<?php

namespace Tests\Feature\Promises;

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\GenerateInstalmentScheduleData;
use App\Features\PromiseTracker\Actions\Data\OffsetObligationsData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\VoidMovementData;
use App\Features\PromiseTracker\Actions\Money\GenerateInstalmentSchedule;
use App\Features\PromiseTracker\Actions\Money\OffsetObligations;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Money\VoidMovement;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\ClosureReason;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Queries\OffsetSuggestions;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ConfirmedMovementWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OffsetObligationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_offsets_pair_movements_allocate_instalments_and_void_as_a_pair(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $party = $profile->parties()->create([
            'kind' => PartyKind::Individual,
            'display_name' => 'Shared counterparty',
            'status' => PartyStatus::Active,
        ]);
        [, $payable] = $this->moneyPromise($user, $profile, $party, Direction::Payable, '100.00', 'Payable promise');
        [, $receivable] = $this->moneyPromise($user, $profile, $party, Direction::Receivable, '60.00', 'Receivable promise');
        $schedule = fn (Obligation $obligation): array => app(GenerateInstalmentSchedule::class)->handle($user, $obligation, GenerateInstalmentScheduleData::fromInput([
            'count' => 2,
            'frequency' => 'weekly',
            'firstDueOn' => today()->addWeek()->toDateString(),
            'payDayOfMonth' => '',
        ]));
        $schedule($payable);
        $schedule($receivable);
        $offset = app(OffsetObligations::class);

        try {
            $offset->handle($user, OffsetObligationsData::fromInput([
                'payableObligationId' => $payable->getKey(),
                'receivableObligationId' => $receivable->getKey(),
                'amount' => '60.01',
                'currency' => 'MYR',
                'occurredOn' => today()->toDateString(),
                'agreementAttested' => true,
            ]));
            self::fail('An offset above the smaller outstanding balance must be rejected.');
        } catch (ValidationException) {
            self::assertSame(0, (int) $payable->moneyMovements()->where('entry', MoneyEntry::Offset->value)->count());
        }

        $pair = $offset->handle($user, OffsetObligationsData::fromInput([
            'payableObligationId' => $payable->getKey(),
            'receivableObligationId' => $receivable->getKey(),
            'amount' => '25.00',
            'currency' => 'MYR',
            'occurredOn' => today()->toDateString(),
            'agreementAttested' => true,
        ]));
        self::assertSame(MoneyEntry::Offset, $pair['payable']->entry);
        self::assertSame(MoneyEntry::Offset, $pair['receivable']->entry);
        self::assertTrue($pair['payable']->calculation['counterparty_agreement_attested']);
        self::assertTrue($pair['receivable']->calculation['counterparty_agreement_attested']);
        self::assertSame($pair['receivable']->getKey(), $pair['payable']->linked_movement_id);
        self::assertSame($pair['payable']->getKey(), $pair['receivable']->linked_movement_id);
        self::assertSame(7500, app(OutstandingBalance::class)->forObligation($payable->fresh())['MYR']);
        self::assertSame(3500, app(OutstandingBalance::class)->forObligation($receivable->fresh())['MYR']);
        self::assertSame(2500, (int) $payable->instalments()->sum('paid_minor'));
        self::assertSame(2500, (int) $receivable->instalments()->sum('paid_minor'));

        app(VoidMovement::class)->handle($user, $pair['payable'], VoidMovementData::fromInput(['reason' => 'Offset entered twice.']));
        self::assertSame(MovementStatus::Voided, $pair['payable']->fresh()->status);
        self::assertSame(MovementStatus::Voided, $pair['receivable']->fresh()->status);
        self::assertSame(0, (int) $payable->instalments()->sum('paid_minor'));
        self::assertSame(0, (int) $receivable->instalments()->sum('paid_minor'));
        self::assertSame(0, (int) $payable->instalments()->firstOrFail()->allocations()->count());
        $this->assertDatabaseHas('activity_entries', ['action' => 'money_movement_voided', 'subject_id' => $pair['receivable']->getKey()]);
    }

    public function test_full_offset_closes_both_obligations_with_offset_reason(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $party = $profile->parties()->create([
            'kind' => PartyKind::Individual,
            'display_name' => 'Balanced counterparty',
            'status' => PartyStatus::Active,
        ]);
        [, $payable] = $this->moneyPromise($user, $profile, $party, Direction::Payable, '20.00', 'Payable balance');
        [, $receivable] = $this->moneyPromise($user, $profile, $party, Direction::Receivable, '20.00', 'Receivable balance');

        app(OffsetObligations::class)->handle($user, OffsetObligationsData::fromInput([
            'payableObligationId' => $payable->getKey(),
            'receivableObligationId' => $receivable->getKey(),
            'amount' => '20.00',
            'currency' => 'MYR',
            'occurredOn' => today()->toDateString(),
            'agreementAttested' => true,
        ]));

        self::assertSame(ClosureReason::Offset, $payable->fresh()->closure_reason);
        self::assertSame(ClosureReason::Offset, $receivable->fresh()->closure_reason);
    }

    public function test_offsets_use_effective_directions_and_require_attestation(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $party = $profile->parties()->create([
            'kind' => PartyKind::Individual,
            'display_name' => 'Overpayment counterparty',
            'status' => PartyStatus::Active,
        ]);
        [, $payable] = $this->moneyPromise($user, $profile, $party, Direction::Payable, '20.00', 'Current payable');
        [, $reversed] = $this->moneyPromise($user, $profile, $party, Direction::Payable, '10.00', 'Overpaid promise');
        app(RecordMoneyMovement::class)->handle($user, $reversed, RecordMovementData::confirmed(1500, 'MYR', MoneyEntry::Payment, today()->toDateString(), allowOverpayment: true));
        $suggestions = app(OffsetSuggestions::class)->forParty($party, $user);
        self::assertCount(1, $suggestions);
        self::assertSame($payable->getKey(), $suggestions[0]['payable_id']);
        self::assertSame($reversed->getKey(), $suggestions[0]['receivable_id']);
        self::assertSame(500, $suggestions[0]['amount_minor']);
        $input = [
            'payableObligationId' => $payable->getKey(),
            'receivableObligationId' => $reversed->getKey(),
            'amount' => '5.00',
            'currency' => 'MYR',
            'occurredOn' => today()->toDateString(),
        ];

        expect(fn () => OffsetObligationsData::fromInput($input))->toThrow(ValidationException::class);
        expect(fn () => OffsetObligationsData::fromInput($input + ['agreementAttested' => false]))->toThrow(ValidationException::class);
        $data = OffsetObligationsData::fromInput($input + ['agreementAttested' => true]);
        $reversed->forceFill(['status' => ObligationStatus::Disputed])->save();
        self::assertSame([], app(OffsetSuggestions::class)->forParty($party, $user));
        expect(fn () => app(OffsetObligations::class)->handle($user, $data))->toThrow(ValidationException::class);
        $reversed->forceFill(['status' => ObligationStatus::Open])->save();

        $payable->shares()->create(['party_id' => $party->getKey(), 'share_bps' => 10000, 'baseline_minor' => 2000]);
        self::assertSame([], app(OffsetSuggestions::class)->forParty($party, $user));
        expect(fn () => app(OffsetObligations::class)->handle($user, $data))->toThrow(ValidationException::class);
        $payable->shares()->delete();

        app(OffsetObligations::class)->handle($user, $data);
        self::assertSame(1500, app(OutstandingBalance::class)->forObligation($payable->fresh())['MYR']);
        self::assertSame(0, app(OutstandingBalance::class)->forObligation($reversed->fresh())['MYR'] ?? 0);
    }

    public function test_direct_writer_rejects_standalone_offset_even_with_forged_attestation(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $party = $profile->parties()->create([
            'kind' => PartyKind::Individual,
            'display_name' => 'Counterparty',
            'status' => PartyStatus::Active,
        ]);
        [, $payable] = $this->moneyPromise($user, $profile, $party, Direction::Payable, '100.00', 'Payable');
        $data = RecordMovementData::confirmed(
            2500,
            'MYR',
            MoneyEntry::Offset,
            today()->toDateString(),
            calculation: ['counterparty_agreement_attested' => true],
            activityAction: 'offset_applied',
        );

        expect(fn () => app(ConfirmedMovementWriter::class)->handle($user, $payable, $data))->toThrow(ValidationException::class);
        self::assertSame(0, $payable->moneyMovements()->where('entry', MoneyEntry::Offset->value)->count());
        self::assertSame(10000, app(OutstandingBalance::class)->forObligation($payable->fresh())['MYR']);
    }

    public function test_void_refuses_a_nonreciprocal_offset_without_altering_either_ledger(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $party = $profile->parties()->create([
            'kind' => PartyKind::Individual,
            'display_name' => 'Counterparty',
            'status' => PartyStatus::Active,
        ]);
        [, $payable] = $this->moneyPromise($user, $profile, $party, Direction::Payable, '100.00', 'Payable');
        [, $receivable] = $this->moneyPromise($user, $profile, $party, Direction::Receivable, '60.00', 'Receivable');
        $pair = app(OffsetObligations::class)->handle($user, OffsetObligationsData::fromInput([
            'payableObligationId' => $payable->getKey(),
            'receivableObligationId' => $receivable->getKey(),
            'amount' => '25.00',
            'currency' => 'MYR',
            'occurredOn' => today()->toDateString(),
            'agreementAttested' => true,
        ]));
        $pair['receivable']->forceFill(['linked_movement_id' => null])->save();

        expect(fn () => app(VoidMovement::class)->handle($user, $pair['payable'], VoidMovementData::fromInput(['reason' => 'Invalid pair'])))->toThrow(ValidationException::class);
        expect($pair['payable']->fresh()->status)->toBe(MovementStatus::Confirmed)
            ->and($pair['receivable']->fresh()->status)->toBe(MovementStatus::Confirmed)
            ->and(app(OutstandingBalance::class)->forObligation($payable->fresh())['MYR'])->toBe(7500)
            ->and(app(OutstandingBalance::class)->forObligation($receivable->fresh())['MYR'])->toBe(3500);
    }

    /** @return array{Record, Obligation} */
    private function moneyPromise(User $user, FinancialProfile $profile, Party $party, Direction $direction, string $amount, string $title): array
    {
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => $party->display_name,
            'partyId' => $party->getKey(),
            'visibility' => 'shared',
            'purpose' => $title,
            'direction' => $direction->value,
            'amount' => $amount,
        ], (string) $profile->base_currency));

        return [$record, $record->obligations->firstOrFail()];
    }
}

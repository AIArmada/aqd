<?php

use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\GenerateInstalmentScheduleData;
use App\Features\PromiseTracker\Actions\Data\OffsetObligationsData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\ReduceObligationData;
use App\Features\PromiseTracker\Actions\Data\SaveNoteData;
use App\Features\PromiseTracker\Actions\Data\ScheduleReminderData;
use App\Features\PromiseTracker\Actions\Data\SettleObligationData;
use App\Features\PromiseTracker\Actions\Data\SnoozeReminderData;
use App\Features\PromiseTracker\Actions\Data\VoidMovementData;
use App\Features\PromiseTracker\Actions\Money\ConfirmProposedMovement;
use App\Features\PromiseTracker\Actions\Money\DismissProposedMovement;
use App\Features\PromiseTracker\Actions\Money\GenerateInstalmentSchedule;
use App\Features\PromiseTracker\Actions\Money\OffsetObligations;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Money\RegenerateInstalments;
use App\Features\PromiseTracker\Actions\Money\VoidMovement;
use App\Features\PromiseTracker\Actions\Obligations\AddObligation;
use App\Features\PromiseTracker\Actions\Obligations\ForgiveObligation;
use App\Features\PromiseTracker\Actions\Obligations\SettleObligation;
use App\Features\PromiseTracker\Actions\Profiles\RemoveMember;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Records\SaveNote;
use App\Features\PromiseTracker\Actions\Reminders\DismissReminder;
use App\Features\PromiseTracker\Actions\Reminders\ScheduleReminder;
use App\Features\PromiseTracker\Actions\Reminders\SendDueReminders;
use App\Features\PromiseTracker\Actions\Reminders\SnoozeReminder;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\ReminderStatus;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

pest()->use(DatabaseMigrations::class);

test('record and obligation writes serialize with workspace revocation before mutating financial history', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = ProfileMember::factory()->create([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $date = today($profile->timezone)->toDateString();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Workspace write boundary',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
        'visibility' => RecordVisibility::Shared->value,
    ], 'MYR'));
    $obligation = $record->obligations()->sole();
    $receivable = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Workspace write boundary',
        'direction' => Direction::Receivable->value,
        'amount' => '50.00',
        'visibility' => RecordVisibility::Shared->value,
    ], 'MYR'))->obligations()->sole();
    $opening = $obligation->moneyMovements()->sole();
    $proposal = $obligation->moneyMovements()->create([
        'entry' => MoneyEntry::Fee,
        'amount_minor' => 100,
        'currency' => 'MYR',
        'occurred_on' => $date,
        'status' => MovementStatus::Proposed,
        'recorded_by' => $owner->getKey(),
    ]);
    $schedule = GenerateInstalmentScheduleData::fromInput([
        'count' => 2, 'frequency' => 'monthly',
        'firstDueOn' => today($profile->timezone)->addMonth()->toDateString(), 'payDayOfMonth' => null,
    ]);
    $offset = OffsetObligationsData::fromInput([
        'payableObligationId' => $obligation->getKey(), 'receivableObligationId' => $receivable->getKey(),
        'amount' => '5.00', 'currency' => 'MYR', 'occurredOn' => $date, 'agreementAttested' => true,
    ]);
    $reminderData = ScheduleReminderData::fromInput(['remindOn' => $date]);
    $reminder = app(ScheduleReminder::class)->handle($owner, $obligation, $reminderData);
    $snoozeData = SnoozeReminderData::fromInput(['until' => today($profile->timezone)->addDay()->toDateString()]);
    $writes = [
        'payment' => fn () => app(RecordMoneyMovement::class)->handle($editor, $obligation, RecordMovementData::settlement(500, 'MYR', $date)),
        'settlement' => fn () => app(SettleObligation::class)->handle($editor, $obligation, SettleObligationData::fromInput([])),
        'forgiveness' => fn () => app(ForgiveObligation::class)->handle($editor, $obligation, ReduceObligationData::fromInput(['amount' => '5.00'], 'MYR')),
        'confirmation' => fn () => app(ConfirmProposedMovement::class)->handle($editor, $proposal),
        'dismissal' => fn () => app(DismissProposedMovement::class)->handle($editor, $proposal),
        'void' => fn () => app(VoidMovement::class)->handle($editor, $opening, VoidMovementData::fromInput(['reason' => 'Correction'])),
        'offset' => fn () => app(OffsetObligations::class)->handle($editor, $offset),
        'schedule' => fn () => app(GenerateInstalmentSchedule::class)->handle($editor, $obligation, $schedule),
        'regeneration' => fn () => app(RegenerateInstalments::class)->handle($editor, $obligation, $schedule),
        'new part' => fn () => app(AddObligation::class)->handle($editor, $record, AddObligationData::fromInput(['direction' => Direction::Payable->value, 'amount' => '5.00'], 'MYR')),
        'reminder' => fn () => app(ScheduleReminder::class)->handle($editor, $obligation, $reminderData),
        'snooze' => fn () => app(SnoozeReminder::class)->handle($editor, $reminder, $snoozeData),
        'dismiss reminder' => fn () => app(DismissReminder::class)->handle($editor, $reminder),
        'note' => fn () => app(SaveNote::class)->handle($editor, $record, SaveNoteData::fromInput(['note' => 'Must not be saved'])),
    ];

    config(['database.connections.record_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('record_writer');

    try {
        $writer->transaction(function () use ($writer, $profile, $writes): void {
            $writer->table('financial_profiles')->where('id', $profile->getKey())->lock('for no key update')->first();

            foreach ($writes as $name => $write) {
                try {
                    DB::transaction(function () use ($write): void {
                        DB::statement("SET LOCAL lock_timeout = '200ms'");
                        $write();
                    });
                    $this->fail('Workspace lock was bypassed by '.$name);
                } catch (QueryException $exception) {
                    expect((string) $exception->getCode())->toBe('55P03');
                }
            }

            try {
                DB::transaction(function (): void {
                    DB::statement("SET LOCAL lock_timeout = '200ms'");
                    app(SendDueReminders::class)->handle();
                });
                $this->fail('Workspace lock was bypassed by reminder delivery');
            } catch (QueryException $exception) {
                expect((string) $exception->getCode())->toBe('55P03');
            }
        });

        app(RemoveMember::class)->handle($owner, $member);
        foreach ($writes as $write) {
            expect($write)->toThrow(AuthorizationException::class);
        }

        expect($record->obligations()->count())->toBe(1)
            ->and($obligation->moneyMovements()->count())->toBe(2)
            ->and($receivable->moneyMovements()->count())->toBe(1)
            ->and($proposal->refresh()->status)->toBe(MovementStatus::Proposed)
            ->and($opening->refresh()->status)->toBe(MovementStatus::Confirmed)
            ->and($obligation->instalments()->count())->toBe(0)
            ->and($record->refresh()->note)->toBeNull();

        expect($reminder->refresh()->status)->toBe(ReminderStatus::Pending)
            ->and(app(SendDueReminders::class)->handle())->toBe(1)
            ->and($reminder->refresh()->status)->toBe(ReminderStatus::Sent);

        app(RecordMoneyMovement::class)->handle($owner, $obligation, RecordMovementData::settlement(500, 'MYR', $date));
        expect($obligation->moneyMovements()->count())->toBe(3);
    } finally {
        DB::purge('record_writer');
    }
});

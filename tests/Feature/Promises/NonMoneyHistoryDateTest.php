<?php

use App\Features\PromiseTracker\Actions\Data\CompleteCommitmentData;
use App\Features\PromiseTracker\Actions\Data\CorrectQuantityReturnData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordQuantityReturnData;
use App\Features\PromiseTracker\Actions\Obligations\CompleteCommitment;
use App\Features\PromiseTracker\Actions\Quantities\CorrectQuantityReturn;
use App\Features\PromiseTracker\Actions\Quantities\ReturnQuantity;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Show;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('quantity return and correction dates must be real calendar dates no later than workspace today', function () {
    $this->travelTo(Carbon::parse('2026-02-01 17:30:00', 'UTC'));
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $part = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Quantity dates',
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Quantity->value,
        'quantityName' => 'Books',
        'quantityTotal' => '3',
        'quantityUnit' => 'items',
    ], 'MYR'))->obligations()->sole();

    expect(fn () => RecordQuantityReturnData::fromInput(['quantity' => '1', 'returnedOn' => '2026-02-01T00:00:00Z']))->toThrow(ValidationException::class)
        ->and(fn () => app(ReturnQuantity::class)->handle($user, $part, RecordQuantityReturnData::fromInput([
            'quantity' => '1', 'returnedOn' => '2026-02-03',
        ])))->toThrow(ValidationException::class);
    $return = app(ReturnQuantity::class)->handle($user, $part, RecordQuantityReturnData::fromInput([
        'quantity' => '1',
        'returnedOn' => '2026-02-02',
    ]));
    expect($return->occurred_on->toDateString())->toBe('2026-02-02');
    expect(fn () => app(CorrectQuantityReturn::class)->handle($user, $return, CorrectQuantityReturnData::fromInput([
        'quantity' => '2',
        'returnedOn' => '2026-02-03',
        'reason' => 'Correction',
    ])))->toThrow(ValidationException::class)
        ->and($return->fresh()->status)->toBe(MovementStatus::Confirmed)
        ->and($part->quantityReturns()->count())->toBe(1);
    $this->travelBack();
});

test('commitment completion defaults to workspace day and permits explicit historical dates but never future dates', function () {
    $this->travelTo(Carbon::parse('2026-02-01 17:30:00', 'UTC'));
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $make = fn (string $party) => app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => $party,
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Commitment->value,
        'doneCriteria' => 'Deliver documents',
    ], 'MYR'));
    $record = $make('Default completion date');
    $part = $record->obligations()->sole();
    expect(fn () => app(CompleteCommitment::class)->handle($user, $part, CompleteCommitmentData::fromInput([
        'completedOn' => '2026-02-03',
    ])))->toThrow(ValidationException::class)
        ->and($part->fresh()->commitmentSubject->completed_at)->toBeNull();
    $subject = app(CompleteCommitment::class)->handle($user, $part, CompleteCommitmentData::fromInput([]));
    expect($subject->completed_at->toDateString())->toBe('2026-02-02');

    $record = $make('Historical completion');
    Livewire::actingAs($user)->test(Show::class, ['profile' => $profile, 'record' => $record])
        ->assertSet('completedOn', '2026-02-02')
        ->set('completedOn', '2026-02-03')
        ->call('completeCommitment')->assertHasErrors('completedOn')
        ->set('completedOn', '2026-01-30')
        ->call('completeCommitment')->assertHasNoErrors();
    expect($record->obligations()->sole()->commitmentSubject->completed_at->toDateString())->toBe('2026-01-30');
    $this->travelBack();
});

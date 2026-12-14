<?php

use App\Features\PromiseTracker\Actions\Data\AttachEvidenceData;
use App\Features\PromiseTracker\Actions\Data\CompleteCommitmentData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\ReopenCommitmentData;
use App\Features\PromiseTracker\Actions\Evidence\AttachEvidence;
use App\Features\PromiseTracker\Actions\Obligations\CompleteCommitment;
use App\Features\PromiseTracker\Actions\Obligations\ReopenCommitment;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Records\DeleteRecord;
use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

pest()->use(DatabaseMigrations::class);

test('completed and reopened commitments retain their original history instead of being deleted', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Commitment history',
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Commitment->value,
        'doneCriteria' => 'Deliver the documents',
    ], 'MYR'));
    $part = $record->obligations()->sole();
    expect($record->canBeDeleted())->toBeTrue();

    app(CompleteCommitment::class)->handle($user, $part, CompleteCommitmentData::fromInput([
        'completedOn' => today($profile->timezone)->toDateString(),
    ]));
    expect($record->canBeDeleted())->toBeFalse()
        ->and(fn () => app(DeleteRecord::class)->handle($user, $record))->toThrow(ValidationException::class);

    app(ReopenCommitment::class)->handle($user, $part, ReopenCommitmentData::fromInput(['reason' => 'Documents require correction']));
    expect($record->canBeDeleted())->toBeFalse()
        ->and(fn () => app(DeleteRecord::class)->handle($user, $record, $part->getKey()))->toThrow(ValidationException::class)
        ->and($part->fresh()->commitmentSubject->completed_at)->toBeNull()
        ->and($profile->activityEntries()->whereIn('action', ['commitment_completed', 'commitment_reopened'])->count())->toBe(2);
});

test('record deletion locks the evidence workspace and all obligation parts before erasing an unused draft', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Deletion boundary',
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Commitment->value,
        'doneCriteria' => 'Deliver the documents',
    ], 'MYR'));
    $part = $record->obligations()->sole();
    config(['database.connections.record_deletion_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('record_deletion_writer');
    $checked = false;
    DB::listen(function (QueryExecuted $query) use ($profile, $record, $part, $writer, &$checked): void {
        if ($checked || $query->connectionName !== DB::getDefaultConnection() || ! str_contains(strtolower($query->sql), 'insert into "activity_entries"')) {
            return;
        }
        $checked = true;
        foreach ([
            'financial_profiles' => $profile->getKey(),
            'records' => $record->getKey(),
            'obligations' => $part->getKey(),
        ] as $table => $id) {
            try {
                $writer->transaction(fn () => $writer->table($table)->where('id', $id)->lock('for update nowait')->first());
                test()->fail('Deletion did not lock '.$table);
            } catch (QueryException $exception) {
                expect((string) $exception->getCode())->toBe('55P03');
            }
        }
    });

    try {
        app(DeleteRecord::class)->handle($user, $record);
        expect($checked)->toBeTrue()->and($record->fresh())->toBeNull();
    } finally {
        DB::getEventDispatcher()->forget(QueryExecuted::class);
        DB::purge('record_deletion_writer');
    }
});

test('record deletion retains the parent of evidence attached before the deletion attempt', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Evidence boundary',
        'direction' => Direction::Payable->value,
        'subjectType' => SubjectType::Commitment->value,
        'doneCriteria' => 'Deliver the documents',
    ], 'MYR'));
    $part = $record->obligations()->sole();
    $attachment = app(AttachEvidence::class)->handle($user, $part, AttachEvidenceData::fromInput([
        'category' => AttachmentCategory::Other->value,
        'linkUrl' => 'https://example.test/evidence',
    ]));
    expect(fn () => app(DeleteRecord::class)->handle($user, $record))->toThrow(ValidationException::class)
        ->and($attachment->fresh())->not->toBeNull()
        ->and($part->fresh())->not->toBeNull();
});

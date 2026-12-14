<?php

use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Actions\Data\AttachEvidenceData;
use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\VoidMovementData;
use App\Features\PromiseTracker\Actions\Evidence\AttachEvidence;
use App\Features\PromiseTracker\Actions\Evidence\DetachEvidence;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Money\VoidMovement;
use App\Features\PromiseTracker\Actions\Obligations\AddObligation;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Show as PromiseShow;
use App\Features\PromiseTracker\Models\ActivityEntry;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('evidence can attach to records and movements without crossing parent scopes', function () {
    Storage::fake('private');
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Evidence person',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
        'note' => null,
    ], 'MYR'));
    $movement = $record->obligations->firstOrFail()->moneyMovements->firstOrFail();

    $recordAttachment = app(AttachEvidence::class)->handle(
        $user,
        $record,
        AttachEvidenceData::fromInput(['category' => AttachmentCategory::Agreement->value], UploadedFile::fake()->create('agreement.pdf', 10, 'application/pdf')),
    );
    $movementAttachment = app(AttachEvidence::class)->handle(
        $user,
        $movement,
        AttachEvidenceData::fromInput([
            'linkUrl' => 'https://example.test/receipt',
            'category' => AttachmentCategory::Receipt->value,
        ]),
    );

    expect($record->attachments()->pluck('id')->all())->toBe([$recordAttachment->id])
        ->and($movement->attachments()->pluck('id')->all())->toBe([$movementAttachment->id])
        ->and($recordAttachment->disk_path)->not->toBeNull()
        ->and($movementAttachment->link_url)->toBe('https://example.test/receipt');
    Storage::disk('private')->assertExists($recordAttachment->disk_path);
});

test('history attach selection identifies the selected evidence target', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'History evidence person',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $movement = app(RecordMoneyMovement::class)->handle(
        $user,
        $record->obligations->firstOrFail(),
        RecordMovementData::settlement(1000, 'MYR', today()->toDateString()),
    );

    $this->actingAs($user);

    Livewire::test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->assertSet('showEvidenceForm', false)
        ->assertDontSee('Save evidence')
        ->call('prepareMovementEvidence', $movement->getKey())
        ->assertSet('evidenceMovementId', $movement->getKey())
        ->assertSet('evidenceReturnId', null)
        ->assertSet('showEvidenceForm', true)
        ->assertSee('Save evidence')
        ->assertSee('Selected for evidence')
        ->assertSee('Evidence will be attached to the selected history item.');
});

test('voiding a movement leaves its evidence reachable and detaching soft deletes it', function () {
    Storage::fake('private');
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Receipt person',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $obligation = $record->obligations->firstOrFail();
    $movement = app(RecordMoneyMovement::class)->handle(
        $user,
        $obligation,
        RecordMovementData::settlement(100, 'MYR', today()->toDateString()),
    );
    $attachment = app(AttachEvidence::class)->handle(
        $user,
        $movement,
        AttachEvidenceData::fromInput(['category' => AttachmentCategory::Receipt->value], UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf')),
    );

    app(VoidMovement::class)->handle($user, $movement, VoidMovementData::fromInput(['reason' => 'Wrong amount.']));

    expect($movement->fresh()->attachments()->whereKey($attachment)->exists())->toBeTrue();
    app(DetachEvidence::class)->handle($user, $attachment);

    expect(Attachment::withTrashed()->find($attachment->getKey())?->deleted_at)->not->toBeNull();
    Storage::disk('private')->assertExists($attachment->disk_path);
    $this->assertDatabaseHas('evidence_disposals', ['disk_path' => $attachment->disk_path]);

    expect(ActivityEntry::query()->where('subject_id', $attachment->getKey())->where('action', 'evidence_detached')->exists())->toBeTrue();
});

test('evidence downloads require the signed profile-scoped route', function () {
    Storage::fake('private');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = $profile->records()->create(['created_by' => $owner->getKey(), 'title' => 'Download record', 'note' => null, 'is_archived' => false]);
    $attachment = app(AttachEvidence::class)->handle(
        $owner,
        $record,
        AttachEvidenceData::fromInput(['category' => AttachmentCategory::Photo->value], UploadedFile::fake()->create('photo.jpg', 10, 'image/jpeg')),
    );
    Storage::disk('private')->assertExists($attachment->disk_path);
    $url = URL::temporarySignedRoute('attachments.download', now()->addMinutes(5), [
        'profile' => $profile,
        'attachment' => $attachment,
    ]);

    $response = $this->actingAs($owner)->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
    $this->actingAs($other)->get($url)->assertNotFound();
    $this->actingAs($owner)->get(str_replace('signature=', 'signature=invalid', $url))->assertNotFound();
    $expiredUrl = URL::temporarySignedRoute('attachments.download', now()->subMinute(), [
        'profile' => $profile,
        'attachment' => $attachment,
    ]);
    $this->actingAs($owner)->get($expiredUrl)->assertNotFound();
});

test('evidence rejects unsupported sources and cleans files when attachment persistence fails', function () {
    Storage::fake('private');
    expect(fn () => AttachEvidenceData::fromInput(['category' => AttachmentCategory::Other->value]))
        ->toThrow(ValidationException::class);
    expect(fn () => AttachEvidenceData::fromInput([
        'linkUrl' => 'https://example.test',
        'category' => AttachmentCategory::Other->value,
    ], UploadedFile::fake()->create('both.txt', 1, 'text/plain')))
        ->toThrow(ValidationException::class);

    $user = User::factory()->create();
    $record = $user->financialProfiles()->firstOrFail()->records()->create([
        'created_by' => $user->getKey(),
        'title' => 'Rollback record',
        'note' => null,
        'is_archived' => false,
    ]);
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains(strtolower($query->sql), 'insert into "attachments"')) {
            throw new RuntimeException('forced attachment persistence failure');
        }
    });

    try {
        expect(fn () => app(AttachEvidence::class)->handle(
            $user,
            $record,
            AttachEvidenceData::fromInput(['category' => AttachmentCategory::Other->value], UploadedFile::fake()->create('rollback.txt', 1, 'text/plain')),
        ))->toThrow(RuntimeException::class, 'forced attachment persistence failure');
    } finally {
        DB::getEventDispatcher()->forget(QueryExecuted::class);
    }
    expect(Storage::disk('private')->allFiles())->toBeEmpty();
});

test('evidence enforces the allowed file types and ten megabyte limit', function () {
    expect(fn () => AttachEvidenceData::fromInput(
        ['category' => AttachmentCategory::Other->value],
        UploadedFile::fake()->create('malware.exe', 10, 'application/x-msdownload'),
    ))->toThrow(ValidationException::class);

    expect(fn () => AttachEvidenceData::fromInput(
        ['category' => AttachmentCategory::Other->value],
        UploadedFile::fake()->create('too-large.pdf', 10241, 'application/pdf'),
    ))->toThrow(ValidationException::class);
});

test('a viewer cannot attach evidence', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $profile->members()->forceCreate([
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
    ]);
    $record = $profile->records()->create(['created_by' => $owner->getKey(), 'visibility' => 'shared', 'title' => 'Read only', 'note' => null, 'is_archived' => false]);

    expect(fn () => app(AttachEvidence::class)->handle(
        $viewer,
        $record,
        AttachEvidenceData::fromInput(['category' => AttachmentCategory::Other->value], UploadedFile::fake()->create('read-only.txt', 1, 'text/plain')),
    ))->toThrow(AuthorizationException::class);
});

test('promise detail cannot detach evidence belonging to another promise in the same profile', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $make = fn (string $name) => app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => $name,
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));
    $record = $make('First evidence record');
    $other = $make('Second evidence record');
    $attachment = app(AttachEvidence::class)->handle($user, $other, AttachEvidenceData::fromInput([
        'category' => AttachmentCategory::Receipt->value,
        'linkUrl' => 'https://example.test/receipt',
    ]));

    Livewire::actingAs($user)->test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->call('detachEvidence', $attachment->getKey())->assertNotFound();

    expect($attachment->fresh()->deleted_at)->toBeNull();
});

test('evidence history target is restricted to the currently selected promise part', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Part evidence',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $second = app(AddObligation::class)->handle($user, $record, AddObligationData::fromInput([
        'direction' => Direction::Receivable->value,
        'amount' => '50.00',
    ], 'MYR'));
    $movement = $second->moneyMovements()->firstOrFail();

    Livewire::actingAs($user)->test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->call('prepareMovementEvidence', $movement->getKey())->assertNotFound();
    Livewire::actingAs($user)->test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->call('prepareMovementEvidence', 'malformed')->assertNotFound();
    Livewire::actingAs($user)->test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->call('selectObligation', $second->getKey())
        ->call('prepareMovementEvidence', $movement->getKey())
        ->set('evidenceLinkUrl', 'https://example.test/receipt')
        ->call('saveEvidence')->assertHasNoErrors();

    expect($movement->attachments()->count())->toBe(1);
});

test('external evidence redirects do not expose a private signed referrer or cache the response', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = $profile->records()->create(['created_by' => $owner->getKey(), 'title' => 'External evidence']);
    $attachment = app(AttachEvidence::class)->handle($owner, $record, AttachEvidenceData::fromInput([
        'category' => AttachmentCategory::Receipt->value,
        'linkUrl' => 'https://example.test/receipt',
    ]));
    $url = URL::temporarySignedRoute('attachments.download', now()->addMinutes(5), ['profile' => $profile, 'attachment' => $attachment]);

    $response = $this->actingAs($owner)->get($url)->assertRedirect('https://example.test/receipt')->assertHeader('Referrer-Policy', 'no-referrer');
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
});

test('rolling back evidence detachment retains the file and leaves no disposal request', function () {
    Storage::fake('private');
    $user = User::factory()->create();
    $record = $user->financialProfiles()->firstOrFail()->records()->create([
        'created_by' => $user->getKey(),
        'title' => 'Retained evidence',
    ]);
    $attachment = app(AttachEvidence::class)->handle(
        $user,
        $record,
        AttachEvidenceData::fromInput(['category' => AttachmentCategory::Receipt->value], UploadedFile::fake()->create('retained.pdf', 10, 'application/pdf')),
    );

    expect(fn () => DB::transaction(function () use ($user, $attachment): void {
        app(DetachEvidence::class)->handle($user, $attachment);

        throw new RuntimeException('forced detachment rollback');
    }))->toThrow(RuntimeException::class, 'forced detachment rollback');

    expect($attachment->fresh()->deleted_at)->toBeNull();
    $this->assertDatabaseMissing('evidence_disposals', ['disk_path' => $attachment->disk_path]);
    Storage::disk('private')->assertExists($attachment->disk_path);
});

test('the evidence target and form are localized and reset after a successful save', function (string $locale) {
    app()->setLocale($locale);
    $user = User::factory()->create(['locale' => $locale]);
    $profile = $user->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Localized evidence',
        'direction' => Direction::Payable->value,
        'amount' => '10.00',
    ], 'MYR'));

    Livewire::actingAs($user)->test(PromiseShow::class, ['profile' => $profile, 'record' => $record])
        ->assertSee(__('promises.evidence_target_choose'))
        ->call('prepareRecordEvidence')
        ->assertSee(__('promises.evidence_target_record'))
        ->set('evidenceLinkUrl', 'https://example.test/agreement')
        ->call('saveEvidence')
        ->assertHasNoErrors()
        ->assertSet('showEvidenceForm', false)
        ->assertSet('evidenceLinkUrl', '')
        ->assertSee(__('promises.evidence_target_choose'));

    expect($record->attachments()->firstOrFail()->link_url)->toBe('https://example.test/agreement');
})->with(['en', 'ms']);

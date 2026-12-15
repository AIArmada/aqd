<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\ImportCsvData;
use App\Features\PromiseTracker\Actions\Imports\ConfirmImportRow;
use App\Features\PromiseTracker\Actions\Imports\DismissImportRow;
use App\Features\PromiseTracker\Actions\Imports\ImportCsv;
use App\Features\PromiseTracker\Actions\Profiles\RemoveMember;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Queries\AccountDeletionReadiness;
use App\Features\PromiseTracker\EntryPoints\Livewire\Imports\Index;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('statement proposals are private to the uploader and duplicate input cannot expose or duplicate another batch', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $membership = ProfileMember::factory()->create(['profile_id' => $profile->getKey(), 'user_id' => $editor->getKey(), 'role' => MemberRole::Editor]);
    $record = app(CreatePromise::class)->handle($editor, $profile, CreatePromiseData::fromInput([
        'partyName' => 'Private import match',
        'direction' => Direction::Payable->value,
        'amount' => '100.00',
    ], 'MYR'));
    $file = fn () => ImportCsvData::fromInput(['file' => UploadedFile::fake()->createWithContent('personal-statement.csv', "occurred_on,amount_minor,currency,description\n2026-10-17,2500,MYR,Private bank narrative\n")]);
    $batch = app(ImportCsv::class)->handle($editor, $profile, $file());
    $row = $batch->rows()->sole();
    expect($batch->created_by)->toBe($editor->getKey())
        ->and($row->suggested_obligation_id)->toBe($record->obligations()->sole()->getKey());
    $ownerBatch = app(ImportCsv::class)->handle($owner, $profile, ImportCsvData::fromInput(['file' => UploadedFile::fake()->createWithContent('owner-statement.csv', "occurred_on,amount_minor,currency,description\n2026-10-17,2500,MYR,Private bank narrative\n")]));
    expect($ownerBatch->created_by)->toBe($owner->getKey())
        ->and($ownerBatch->getKey())->not->toBe($batch->getKey())
        ->and($ownerBatch->rows()->sole()->getKey())->not->toBe($row->getKey());
    expect(app(ImportCsv::class)->handle($editor, $profile, $file())->getKey())->toBe($batch->getKey());
    expect(fn () => app(ConfirmImportRow::class)->handle($owner, $row))->toThrow(AuthorizationException::class);
    expect(fn () => app(DismissImportRow::class)->handle($owner, $row))->toThrow(AuthorizationException::class);
    Livewire::actingAs($owner)->test(Index::class, ['profile' => $profile])
        ->assertSee('owner-statement.csv')
        ->assertDontSee('personal-statement.csv')
        ->assertDontSee('import-row-'.$row->getKey())
        ->call('confirm', $row->getKey())->assertNotFound();
    $screen = Livewire::actingAs($editor)->test(Index::class, ['profile' => $profile])
        ->assertSee('personal-statement.csv')
        ->assertSee('Private bank narrative');
    expect(app(AccountDeletionReadiness::class)->blockers($owner))->toContain('app.account_deletion_history_review');
    app(RemoveMember::class)->handle($owner, $membership);
    $screen->call('$refresh')->assertForbidden();
    expect(fn () => app(ConfirmImportRow::class)->handle($editor, $row))->toThrow(AuthorizationException::class);
    expect(fn () => app(DismissImportRow::class)->handle($editor, $row))->toThrow(AuthorizationException::class);
    $url = route('private-statements.export');
    $this->actingAs($editor)->get($url)->assertRedirect(route('password.confirm'));
    $response = $this->withSession(['auth.password_confirmed_at' => time()])->get($url)->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
    expect($response->streamedContent())->toContain('personal-statement.csv', 'Private bank narrative')->not->toContain('Private import match');
    $foreign = $this->actingAs($owner)->get($url)->assertOk();
    expect($foreign->streamedContent())->not->toContain('personal-statement.csv', 'Private bank narrative');
    expect($row->fresh()->status)->toBe(ImportRowStatus::Pending)
        ->and($profile->importBatches()->count())->toBe(2);
});

test('an uploader can dismiss an unmatched proposal without creating a ledger movement', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $batch = app(ImportCsv::class)->handle($owner, $profile, ImportCsvData::fromInput([
        'file' => UploadedFile::fake()->createWithContent('unmatched.csv', "occurred_on,amount_minor,currency,description\n2026-10-17,2500,MYR,Unmatched transaction\n"),
    ]));
    $row = $batch->rows()->sole();
    expect($row->suggested_obligation_id)->toBeNull();
    Livewire::actingAs($owner)->test(Index::class, ['profile' => $profile])
        ->call('dismiss', $row->getKey())->assertHasNoErrors();
    expect($row->fresh()->status)->toBe(ImportRowStatus::Dismissed)
        ->and($profile->records()->count())->toBe(0);
});

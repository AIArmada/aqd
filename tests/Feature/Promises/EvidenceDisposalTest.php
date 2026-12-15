<?php

use App\Features\PromiseTracker\Actions\Data\AttachEvidenceData;
use App\Features\PromiseTracker\Actions\Evidence\AttachEvidence;
use App\Features\PromiseTracker\Actions\Evidence\DetachEvidence;
use App\Features\PromiseTracker\Actions\Evidence\DisposeDetachedEvidence;
use App\Features\PromiseTracker\Actions\Evidence\ReconcileEvidenceUploads;
use App\Features\PromiseTracker\Domain\Attachments\EvidenceUploadIntent;
use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

pest()->use(DatabaseMigrations::class);

test('evidence disposal sees only committed requests and retries storage failures', function () {
    Storage::fake('private');
    $user = User::factory()->create();
    $record = $user->financialProfiles()->firstOrFail()->records()->create([
        'created_by' => $user->getKey(),
        'title' => 'Evidence disposal',
    ]);
    $attachment = app(AttachEvidence::class)->handle(
        $user,
        $record,
        AttachEvidenceData::fromInput(['category' => AttachmentCategory::Receipt->value], UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\nreceipt bytes\n%%EOF")),
    );
    $path = $attachment->disk_path;
    expect($path)->not->toBeNull();
    config(['database.connections.disposal_reader' => config('database.connections.pgsql')]);
    $reader = DB::connection('disposal_reader');

    try {
        DB::transaction(function () use ($user, $attachment, $path, $reader): void {
            app(DetachEvidence::class)->handle($user, $attachment);

            expect($reader->table('evidence_disposals')->where('disk_path', $path)->exists())->toBeFalse();
            expect(fn () => app(DisposeDetachedEvidence::class)->handle())->toThrow(LogicException::class);
            Storage::disk('private')->assertExists($path);
        });

        expect($reader->table('evidence_disposals')->where('disk_path', $path)->exists())->toBeTrue();
    } finally {
        DB::purge('disposal_reader');
    }

    $manager = Storage::getFacadeRoot();
    $failingDisk = Mockery::mock(FilesystemAdapter::class);
    $failingDisk->shouldReceive('delete')->once()->with($path)->andReturn(false);
    Storage::shouldReceive('disk')->once()->with('private')->andReturn($failingDisk);

    try {
        $this->artisan('evidence:dispose-detached')->assertFailed();
    } finally {
        Storage::swap($manager);
    }

    $this->assertDatabaseHas('evidence_disposals', ['disk_path' => $path]);
    Storage::disk('private')->assertExists($path);

    $this->artisan('evidence:dispose-detached')->assertSuccessful();

    Storage::disk('private')->assertMissing($path);
    $this->assertDatabaseMissing('evidence_disposals', ['disk_path' => $path]);
    $this->artisan('evidence:dispose-detached')->assertSuccessful();
});

test('upload reconciliation skips uncommitted writers and removes only rolled-back bytes', function () {
    Storage::fake('private');
    $user = User::factory()->create();
    $record = $user->financialProfiles()->firstOrFail()->records()->create([
        'created_by' => $user->getKey(),
        'title' => 'Evidence upload journal',
    ]);
    $upload = fn (string $content = "%PDF-1.4\ncommitted receipt bytes\n%%EOF") => app(AttachEvidence::class)->handle(
        $user,
        $record,
        AttachEvidenceData::fromInput(['category' => AttachmentCategory::Receipt->value], UploadedFile::fake()->createWithContent('receipt.pdf', $content)),
    );
    $committed = $upload();
    $disk = Storage::disk('private');
    expect($disk->files(EvidenceUploadIntent::DIRECTORY))->toHaveCount(1);
    config(['database.connections.upload_reader' => config('database.connections.pgsql')]);
    $original = DB::getDefaultConnection();
    $writer = DB::connection($original);
    $writer->beginTransaction();

    try {
        $rolledBack = $upload("%PDF-1.4\nrolled back receipt bytes\n%%EOF");
        expect($disk->files(EvidenceUploadIntent::DIRECTORY))->toHaveCount(2);
        DB::setDefaultConnection('upload_reader');

        try {
            expect(app(ReconcileEvidenceUploads::class)->handle())->toBe(0);
            expect($disk->files(EvidenceUploadIntent::DIRECTORY))->toHaveCount(1);
            $disk->assertExists($committed->disk_path);
            $disk->assertExists($rolledBack->disk_path);
        } finally {
            DB::setDefaultConnection($original);
        }
    } finally {
        $writer->rollBack();
        DB::purge('upload_reader');
    }

    expect($rolledBack->fresh())->toBeNull();
    $disk->assertExists($rolledBack->disk_path);

    $this->artisan('evidence:reconcile-uploads')->assertSuccessful();
    $disk->assertMissing($rolledBack->disk_path);
    $disk->assertExists($committed->disk_path);
    expect($disk->files(EvidenceUploadIntent::DIRECTORY))->toBe([]);
});

test('failed attachment persistence leaves a durable cleanup intent and no attachment row', function () {
    Storage::fake('private');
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
            AttachEvidenceData::fromInput(['category' => AttachmentCategory::Other->value], UploadedFile::fake()->createWithContent('rollback.txt', "rollback text\n")),
        ))->toThrow(RuntimeException::class, 'forced attachment persistence failure');
    } finally {
        DB::getEventDispatcher()->forget(QueryExecuted::class);
    }
    expect($record->attachments()->count())->toBe(0);
    expect(Storage::disk('private')->files(EvidenceUploadIntent::DIRECTORY))->toHaveCount(1);
    $this->artisan('evidence:reconcile-uploads')->assertSuccessful();
    expect(Storage::disk('private')->allFiles())->toBeEmpty();
});

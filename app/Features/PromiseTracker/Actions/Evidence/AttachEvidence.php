<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Evidence;

use App\Features\PromiseTracker\Actions\Data\AttachEvidenceData;
use App\Features\PromiseTracker\Domain\Attachments\AttachmentParent;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\FileSignatureEvidenceScanner;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class AttachEvidence
{
    public function __construct(
        private readonly AttachmentParent $attachmentParent,
        private readonly ActivityLogger $activityLogger,
        private readonly FileSignatureEvidenceScanner $scanner,
        private readonly PrepareEvidenceUpload $prepareUpload,
    ) {}

    public function handle(User $user, Model $parent, AttachEvidenceData $data): Attachment
    {
        Gate::forUser($user)->authorize('create', [Attachment::class, $parent]);
        $profile = $this->attachmentParent->profile($parent);

        return DB::transaction(function () use ($user, $parent, $data, $profile): Attachment {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            $parent->refresh();
            if (! $this->attachmentParent->profile($parent)->is($profile)) {
                throw ValidationException::withMessages(['evidence' => 'The evidence parent has moved. Reload the promise.']);
            }
            Gate::forUser($user)->authorize('create', [Attachment::class, $parent]);

            $contentHash = null;
            $quarantineStatus = QuarantineStatus::SignatureChecked;
            if ($data->file !== null) {
                $path = $data->file->getRealPath();
                if ($path === false || ! str_starts_with($path, '/')) {
                    throw ValidationException::withMessages(['evidence' => 'The evidence file could not be checked.']);
                }
                $quarantineStatus = $this->scanner->scan($path, $data->file->getMimeType());
                if ($quarantineStatus === QuarantineStatus::Rejected) {
                    throw ValidationException::withMessages(['evidence' => 'The file signature does not match its type, so it was not stored.']);
                }
                $contentHash = hash_file('sha256', $path) ?: null;
                if ($contentHash !== null) {
                    $duplicate = Attachment::query()
                        ->where('profile_id', $profile->getKey())
                        ->where('content_hash', $contentHash)
                        ->exists();
                    if ($duplicate) {
                        throw ValidationException::withMessages(['evidence' => 'This file is already attached in this workspace under the same content. Attach it once and reuse that copy.']);
                    }
                }
            }

            $originalName = $data->file?->getClientOriginalName() ?? (parse_url((string) $data->linkUrl, PHP_URL_HOST) ?: 'Evidence link');
            $mime = $data->file?->getMimeType();
            $size = $data->file?->getSize();
            $diskPath = null;

            if ($data->file !== null) {
                $directory = 'attachments/'.$profile->getKey().'/'.Str::uuid();
                $storedName = Str::uuid().'-'.Str::slug(pathinfo($originalName, PATHINFO_FILENAME));
                $extension = $data->file->guessExtension();
                $storedPath = $directory.'/'.$storedName.($extension ? '.'.$extension : '');
                $this->prepareUpload->handle($storedPath);
                if (! Storage::disk('private')->putFileAs($directory, $data->file, basename($storedPath))) {
                    throw new RuntimeException('Evidence file could not be stored.');
                }
                $diskPath = $storedPath;
            }

            $attachment = $this->attachmentParent->attachments($parent)->create([
                'profile_id' => $profile->getKey(),
                'attachable_type' => $parent->getMorphClass(),
                'attachable_id' => $parent->getKey(),
                'disk_path' => $diskPath,
                'link_url' => $data->linkUrl,
                'original_name' => Str::limit(basename($originalName), 255, ''),
                'mime' => $mime,
                'size_bytes' => $size,
                'category' => $data->category,
                'content_hash' => $contentHash,
                'provenance' => $data->provenance,
                'is_shared' => $data->shared,
                'quarantine_status' => $quarantineStatus,
                'recorded_by' => $user->getKey(),
                'created_at' => now(),
            ]);

            $this->activityLogger->record(
                $profile,
                $user,
                $attachment,
                'evidence_attached',
                after: [
                    'attachment_id' => $attachment->getKey(),
                    'category' => $data->category->value,
                    'provenance' => $data->provenance->value,
                    'is_shared' => $data->shared,
                    'quarantine_status' => $quarantineStatus->value,
                    'parent_type' => $parent->getMorphClass(),
                    'parent_id' => $parent->getKey(),
                ],
            );

            return $attachment;
        });
    }
}

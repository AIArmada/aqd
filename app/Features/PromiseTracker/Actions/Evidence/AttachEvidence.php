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
use App\Features\PromiseTracker\Persistence\PolicyEvidenceScanner;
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
        private readonly PolicyEvidenceScanner $scanner,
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
            $duplicateSource = null;
            if ($data->file !== null) {
                $path = $data->file->getRealPath();
                if ($path === false || ! str_starts_with($path, '/')) {
                    throw ValidationException::withMessages(['evidence' => 'The evidence file could not be checked.']);
                }
                $quarantineStatus = $this->scanner->scan($path, $data->file->getMimeType());
                if ($quarantineStatus === QuarantineStatus::ScanRejected) {
                    throw ValidationException::withMessages(['evidence' => 'The file failed its signature or malware checks, so it was not stored.']);
                }
                $contentHash = hash_file('sha256', $path) ?: null;
                if ($contentHash !== null) {
                    $duplicateSource = Attachment::query()
                        ->where('profile_id', $profile->getKey())
                        ->where('content_hash', $contentHash)
                        ->whereNotNull('disk_path')
                        ->oldest('created_at')
                        ->first();
                    if ($duplicateSource !== null
                        && $duplicateSource->attachable_type === $parent->getMorphClass()
                        && (string) $duplicateSource->attachable_id === (string) $parent->getKey()) {
                        if ($duplicateSource->category !== $data->category
                            || $duplicateSource->is_shared !== $data->shared
                            || $duplicateSource->provenance !== $data->provenance) {
                            $duplicateSource->forceFill([
                                'category' => $data->category,
                                'is_shared' => $data->shared,
                                'provenance' => $data->provenance,
                            ])->save();
                            $this->activityLogger->record(
                                $profile,
                                $user,
                                $duplicateSource,
                                'evidence_attachment_updated',
                                after: [
                                    'category' => $data->category->value,
                                    'is_shared' => $data->shared,
                                    'provenance' => $data->provenance->value,
                                    'reused_existing_content' => true,
                                ],
                            );
                        }

                        return $duplicateSource->refresh();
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
                if ($duplicateSource !== null) {
                    $sourcePath = $duplicateSource->disk_path;
                    $bytes = $sourcePath === null ? false : Storage::disk('private')->get($sourcePath);
                    if (! is_string($bytes) || ! Storage::disk('private')->put($storedPath, $bytes)) {
                        throw ValidationException::withMessages(['evidence' => 'The existing copy of this file could not be reused.']);
                    }
                    $quarantineStatus = $duplicateSource->quarantine_status === QuarantineStatus::ScanClean
                        ? QuarantineStatus::ScanClean
                        : $quarantineStatus;
                } elseif (! Storage::disk('private')->putFileAs($directory, $data->file, basename($storedPath))) {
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
                    'reused_existing_content' => $duplicateSource !== null,
                    'parent_type' => $parent->getMorphClass(),
                    'parent_id' => $parent->getKey(),
                ],
            );

            return $attachment;
        });
    }
}

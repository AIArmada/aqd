<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Evidence;

use App\Features\PromiseTracker\Domain\Attachments\AttachmentDownloadPolicy;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\PolicyEvidenceScanner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final readonly class ReleaseEvidenceFromQuarantine
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly PolicyEvidenceScanner $scanner,
    ) {}

    public function handle(User $user, Attachment $attachment): Attachment
    {
        Gate::forUser($user)->authorize('release', $attachment);
        if ($attachment->quarantine_status === QuarantineStatus::ScanRejected) {
            throw ValidationException::withMessages(['evidence' => 'This file was rejected by its checks and cannot be released.']);
        }
        if ($attachment->disk_path === null || ! Storage::disk('private')->exists($attachment->disk_path)) {
            throw ValidationException::withMessages(['evidence' => 'The stored file is unavailable, so it cannot be checked or released.']);
        }

        $result = $this->scanner->scan(Storage::disk('private')->path($attachment->disk_path), $attachment->mime);

        $locked = DB::transaction(function () use ($user, $attachment, $result): Attachment {
            FinancialProfile::query()->whereKey($attachment->profile_id)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('release', $attachment);
            $locked = Attachment::query()->whereKey($attachment->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->quarantine_status === QuarantineStatus::ScanRejected) {
                throw ValidationException::withMessages(['evidence' => 'This file was rejected by its checks and cannot be released.']);
            }
            $before = $locked->quarantine_status;
            $locked->forceFill(['quarantine_status' => $result])->save();
            $this->activityLogger->record(
                $locked->profile,
                $user,
                $locked,
                'evidence_rescan_recorded',
                before: ['quarantine_status' => $before->value],
                after: ['quarantine_status' => $result->value, 'check' => 'signature+malware_policy'],
            );

            return $locked->refresh();
        });

        if (! app(AttachmentDownloadPolicy::class)->canDownload($locked)) {
            throw ValidationException::withMessages(['evidence' => $result === QuarantineStatus::ScanUnavailable
                ? 'Malware scanning is unavailable, so this file remains blocked. No override is available.'
                : 'This file has not cleared the required checks and remains blocked. No override is available.']);
        }

        return $locked;
    }
}

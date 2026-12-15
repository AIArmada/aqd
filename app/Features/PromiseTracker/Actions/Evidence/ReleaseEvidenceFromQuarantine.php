<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Evidence;

use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\FileSignatureEvidenceScanner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final readonly class ReleaseEvidenceFromQuarantine
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly FileSignatureEvidenceScanner $scanner,
    ) {}

    public function handle(User $user, Attachment $attachment): Attachment
    {
        Gate::forUser($user)->authorize('release', $attachment);

        return DB::transaction(function () use ($user, $attachment): Attachment {
            FinancialProfile::query()->whereKey($attachment->profile_id)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('release', $attachment);
            $locked = Attachment::query()->whereKey($attachment->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->quarantine_status !== QuarantineStatus::Pending) {
                throw ValidationException::withMessages(['evidence' => 'Only evidence awaiting its signature check can be released.']);
            }
            if ($locked->disk_path === null || ! Storage::disk('private')->exists($locked->disk_path)) {
                throw ValidationException::withMessages(['evidence' => 'The stored file is unavailable, so it cannot be signature-checked or released.']);
            }
            $path = Storage::disk('private')->path($locked->disk_path);
            $result = $this->scanner->scan($path, $locked->mime);
            if ($result !== QuarantineStatus::SignatureChecked) {
                throw ValidationException::withMessages(['evidence' => 'This file cannot be released: its signature is unrecognized or does not match its type. Signature checking is not malware scanning.']);
            }

            $locked->forceFill(['quarantine_status' => QuarantineStatus::SignatureChecked])->save();
            $this->activityLogger->record(
                $locked->profile,
                $user,
                $locked,
                'evidence_released_from_quarantine',
                before: ['quarantine_status' => QuarantineStatus::Pending->value],
                after: ['quarantine_status' => QuarantineStatus::SignatureChecked->value, 'check' => 'file_signature'],
            );

            return $locked->refresh();
        });
    }
}

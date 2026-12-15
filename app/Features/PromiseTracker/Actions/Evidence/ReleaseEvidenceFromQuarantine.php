<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Evidence;

use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class ReleaseEvidenceFromQuarantine
{
    public function __construct(private readonly ActivityLogger $activityLogger) {}

    public function handle(User $user, Attachment $attachment): Attachment
    {
        Gate::forUser($user)->authorize('release', $attachment);

        return DB::transaction(function () use ($user, $attachment): Attachment {
            FinancialProfile::query()->whereKey($attachment->profile_id)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('release', $attachment);
            $locked = Attachment::query()->whereKey($attachment->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->quarantine_status !== QuarantineStatus::Pending) {
                throw ValidationException::withMessages(['evidence' => 'Only evidence awaiting file checks can be released.']);
            }

            $locked->forceFill(['quarantine_status' => QuarantineStatus::Cleared])->save();
            $this->activityLogger->record(
                $locked->profile,
                $user,
                $locked,
                'evidence_released_from_quarantine',
                before: ['quarantine_status' => QuarantineStatus::Pending->value],
                after: ['quarantine_status' => QuarantineStatus::Cleared->value],
            );

            return $locked->refresh();
        });
    }
}

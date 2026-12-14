<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Evidence;

use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class DetachEvidence
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly ScheduleEvidenceDisposal $scheduleEvidenceDisposal) {}

    public function handle(User $user, Attachment $attachment): void
    {
        $attachment->loadMissing('attachable');
        Gate::forUser($user)->authorize('delete', $attachment);

        DB::transaction(function () use ($user, $attachment): void {
            $profile = FinancialProfile::query()->whereKey($attachment->profile_id)->lockForUpdate()->firstOrFail();
            $attachment = Attachment::query()->whereKey($attachment->getKey())->where('profile_id', $profile->getKey())->lockForUpdate()->firstOrFail();
            $attachment->loadMissing('attachable');
            Gate::forUser($user)->authorize('delete', $attachment);

            if ($attachment->disk_path !== null) {
                $this->scheduleEvidenceDisposal->handle($attachment->disk_path);
            }

            $this->activityLogger->record(
                $attachment->profile,
                $user,
                $attachment,
                'evidence_detached',
                before: ['attachment_id' => $attachment->getKey()],
            );
            $attachment->delete();
        });
    }
}

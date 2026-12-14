<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Continuity;

use App\Features\PromiseTracker\Domain\Enums\LegacyAccessStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\LegacyAccessRequest;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ReviewLegacyAccessRequest
{
    public const int ACCESS_DAYS = 30;

    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly ProfileAccess $profileAccess,
    ) {}

    public function handle(User $reviewer, LegacyAccessRequest $request, string $decision, ?string $note = null): LegacyAccessRequest
    {
        if (! in_array($decision, ['approve', 'deny'], true)) {
            throw new \InvalidArgumentException('Unsupported legacy access decision.');
        }
        $request->loadMissing('profile', 'trustedContact');
        if (! $this->profileAccess->can($reviewer, $request->profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($reviewer, $request, $decision, $note): LegacyAccessRequest {
            $profile = FinancialProfile::query()->whereKey($request->financial_profile_id)->lockForUpdate()->firstOrFail();
            if (! $this->profileAccess->can($reviewer, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                throw new AuthorizationException;
            }
            $locked = LegacyAccessRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
            $locked->loadMissing('trustedContact');

            if ($locked->trustedContact->nominated_by === $reviewer->getKey()) {
                throw ValidationException::withMessages(['decision' => 'The person who nominated this trusted contact cannot independently approve their access. Another workspace owner must review it.']);
            }
            if ($locked->status !== LegacyAccessStatus::UnderReview) {
                throw ValidationException::withMessages(['decision' => 'This request is not awaiting review.']);
            }

            $approved = $decision === 'approve';
            $locked->forceFill([
                'status' => $approved ? LegacyAccessStatus::Approved : LegacyAccessStatus::Denied,
                'access_expires_at' => $approved ? now()->addDays(self::ACCESS_DAYS) : null,
                'decided_by' => $reviewer->getKey(),
                'decision_note' => $note,
                'decided_at' => now(),
            ])->save();

            $this->activityLogger->record(
                $profile,
                $reviewer,
                $locked,
                $approved ? 'legacy_access_approved' : 'legacy_access_denied',
                after: [
                    'status' => $locked->status->value,
                    'decision_note' => $note,
                    'access_expires_at' => $locked->access_expires_at?->toIso8601String(),
                ],
            );

            return $locked->refresh();
        });
    }
}

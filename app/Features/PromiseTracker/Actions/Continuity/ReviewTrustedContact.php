<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Continuity;

use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class ReviewTrustedContact
{
    public function __construct(private readonly ActivityLogger $activityLogger) {}

    public function handle(User $user, TrustedContact $contact): TrustedContact
    {
        $contact->loadMissing('profile');
        Gate::forUser($user)->authorize('update', $contact->profile);

        return DB::transaction(function () use ($user, $contact): TrustedContact {
            $profile = FinancialProfile::query()->whereKey($contact->financial_profile_id)->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('update', $profile);
            $locked = TrustedContact::query()->whereKey($contact->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== TrustedContactStatus::Verified) {
                throw ValidationException::withMessages(['trustedContact' => 'Only a verified trusted contact can be reviewed.']);
            }

            $locked->forceFill([
                'last_reviewed_at' => now(),
                'review_due_at' => now()->addDays(VerifyTrustedContact::REVIEW_DAYS),
            ])->save();

            $this->activityLogger->record(
                $profile,
                $user,
                $locked,
                'trusted_contact_reviewed',
                after: ['review_due_at' => $locked->review_due_at?->toIso8601String()],
            );

            return $locked->refresh();
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Proposals;

use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\ProposalLifecycle;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class SendRecordProposal
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly ProposalLifecycle $lifecycle,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, RecordProposal $proposal): RecordProposal
    {
        $proposal->loadMissing('record.profile');
        Gate::forUser($user)->authorize('recordMovement', $proposal->obligation);

        $this->lifecycle->expireIfStale($proposal, $user);

        return DB::transaction(function () use ($user, $proposal): RecordProposal {
            $lockedRecord = $this->writeLock->record((string) $proposal->record_id);
            $lockedRecord->loadMissing('profile');
            $locked = RecordProposal::query()->where('record_id', $lockedRecord->getKey())->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();
            $locked->setRelation('record', $lockedRecord);
            Gate::forUser($user)->authorize('recordMovement', $locked->obligation);

            if ($locked->originator_user_id !== $user->getKey()) {
                throw ValidationException::withMessages(['proposal' => 'Only the person who drafted this proposal can send it.']);
            }
            if ($locked->status !== ProposalStatus::Draft) {
                throw ValidationException::withMessages(['proposal' => 'Only a draft proposal can be sent.']);
            }
            if ($locked->effectiveStatus() !== ProposalStatus::Draft) {
                throw ValidationException::withMessages(['proposal' => 'This proposal has expired. Create a new one.']);
            }

            $locked->forceFill(['status' => ProposalStatus::Sent])->save();
            $this->activityLogger->record(
                $lockedRecord->profile,
                $user,
                $locked,
                'record_proposal_sent',
                before: ['status' => ProposalStatus::Draft->value],
                after: ['status' => ProposalStatus::Sent->value, 'expires_at' => $locked->expires_at->toIso8601String()],
            );
            $this->lifecycle->notifyProfile($lockedRecord, $locked, NotificationType::ProposalSent, $user);

            return $locked->refresh();
        });
    }
}

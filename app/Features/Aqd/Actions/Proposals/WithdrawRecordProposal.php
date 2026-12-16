<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Proposals;

use App\Features\Aqd\Domain\Enums\ProposalStatus;
use App\Features\Aqd\Models\RecordProposal;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ActivityLogger;
use App\Features\Aqd\Persistence\ProposalLifecycle;
use App\Features\Aqd\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class WithdrawRecordProposal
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
                throw ValidationException::withMessages(['proposal' => 'Only the originator can withdraw this proposal.']);
            }
            if (! $locked->effectiveStatus()->isOpen()) {
                throw ValidationException::withMessages(['proposal' => 'This proposal can no longer be withdrawn.']);
            }

            $before = $locked->status;
            $this->lifecycle->markResponded($locked, ProposalStatus::Withdrawn, (string) $user->name);
            $this->activityLogger->record(
                $lockedRecord->profile,
                $user,
                $locked,
                'record_proposal_withdrawn',
                before: ['status' => $before->value],
                after: ['status' => ProposalStatus::Withdrawn->value],
            );

            return $locked->refresh();
        });
    }
}

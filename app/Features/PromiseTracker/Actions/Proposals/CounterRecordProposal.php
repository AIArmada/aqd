<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Proposals;

use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ProposalOrigin;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\ProposalLifecycle;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class CounterRecordProposal
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly ProposalLifecycle $lifecycle,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, RecordProposal $proposal, CreateRecordProposalData $data): RecordProposal
    {
        $proposal->loadMissing('record.profile', 'obligation.record.profile');
        Gate::forUser($user)->authorize('recordMovement', $proposal->obligation);
        if ($proposal->origin === ProposalOrigin::Profile) {
            throw ValidationException::withMessages(['proposal' => 'This proposal was made by the recording profile. Withdraw it and create a new one instead of countering it here.']);
        }
        $this->lifecycle->expireIfStale($proposal, $user);

        return DB::transaction(function () use ($user, $proposal, $data): RecordProposal {
            $lockedRecord = $this->writeLock->record((string) $proposal->record_id);
            $lockedRecord->loadMissing('profile');
            $locked = RecordProposal::query()->where('record_id', $lockedRecord->getKey())->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();
            $locked->setRelation('record', $lockedRecord);
            $lockedObligation = $this->writeLock->obligation($locked->obligation);
            $lockedObligation->loadMissing('record.profile', 'moneySubject');
            Gate::forUser($user)->authorize('recordMovement', $lockedObligation);

            if ($locked->origin === ProposalOrigin::Profile) {
                throw ValidationException::withMessages(['proposal' => 'This proposal was made by the recording profile. Withdraw it and create a new one instead of countering it here.']);
            }
            if ($locked->effectiveStatus() !== ProposalStatus::Sent) {
                throw ValidationException::withMessages(['proposal' => 'This proposal is not awaiting a response.']);
            }

            $counter = $this->lifecycle->create(
                $lockedRecord,
                $lockedObligation,
                ProposalOrigin::Profile,
                $user,
                null,
                (string) $user->name,
                $data->withSend(true),
                $locked,
            );
            $this->lifecycle->markResponded($locked, ProposalStatus::CounterProposed, (string) $user->name);
            $this->activityLogger->record(
                $lockedRecord->profile,
                $user,
                $locked,
                'record_proposal_countered',
                before: ['status' => ProposalStatus::Sent->value],
                after: ['status' => ProposalStatus::CounterProposed->value, 'counter_proposal_id' => $counter->getKey(), 'counter_version' => $counter->version],
            );
            $this->lifecycle->notifyProfile($lockedRecord, $counter, NotificationType::ProposalCountered, $user);

            return $counter;
        });
    }
}

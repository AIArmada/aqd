<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Proposals;

use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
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

final readonly class RespondToRecordProposal
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly ProposalLifecycle $lifecycle,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, RecordProposal $proposal, string $response): RecordProposal
    {
        if (! in_array($response, ['accept', 'decline'], true)) {
            throw new \InvalidArgumentException('Unsupported proposal response.');
        }
        $proposal->loadMissing('record.profile', 'obligation.record.profile');
        Gate::forUser($user)->authorize('recordMovement', $proposal->obligation);
        if ($proposal->origin === ProposalOrigin::Profile) {
            throw ValidationException::withMessages(['proposal' => 'This proposal was made by the recording profile. Only the invited recipient can respond to it, through their invitation or recorded consent; withdraw it to cancel.']);
        }
        $this->lifecycle->expireIfStale($proposal, $user);

        return DB::transaction(function () use ($user, $proposal, $response): RecordProposal {
            $lockedRecord = $this->writeLock->record((string) $proposal->record_id);
            $lockedRecord->loadMissing('profile');
            $locked = RecordProposal::query()->where('record_id', $lockedRecord->getKey())->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();
            $locked->setRelation('record', $lockedRecord);
            $lockedObligation = $this->writeLock->obligation($locked->obligation);
            $lockedObligation->loadMissing('record.profile', 'moneySubject');
            Gate::forUser($user)->authorize('recordMovement', $lockedObligation);

            if ($locked->origin === ProposalOrigin::Profile) {
                throw ValidationException::withMessages(['proposal' => 'This proposal was made by the recording profile. Only the invited recipient can respond to it, through their invitation or recorded consent; withdraw it to cancel.']);
            }
            if ($locked->effectiveStatus() !== ProposalStatus::Sent) {
                throw ValidationException::withMessages(['proposal' => 'This proposal is not awaiting a response.']);
            }
            if ($locked->kind === ProposalKind::TriPartySettlement && $response === 'accept') {
                throw ValidationException::withMessages(['proposal' => 'A settlement applies automatically once every named party has consented.']);
            }

            if ($response === 'decline') {
                $this->lifecycle->markResponded($locked, ProposalStatus::Declined, (string) $user->name);
                $this->activityLogger->record(
                    $lockedRecord->profile,
                    $user,
                    $locked,
                    'record_proposal_declined',
                    before: ['status' => ProposalStatus::Sent->value],
                    after: ['status' => ProposalStatus::Declined->value, 'kind' => $locked->kind->value],
                );
                $this->lifecycle->notifyProfile($lockedRecord, $locked, NotificationType::ProposalDeclined, $user);

                return $locked->refresh();
            }

            $actorUser = $locked->origin === ProposalOrigin::Profile
                ? $locked->originatorUser
                : $user;
            if ($actorUser === null) {
                throw ValidationException::withMessages(['proposal' => 'This proposal cannot be applied.']);
            }
            $this->lifecycle->applyAccepted($locked, $lockedObligation, $actorUser, (string) $user->name);
            $this->lifecycle->notifyProfile($lockedRecord, $locked, NotificationType::ProposalAccepted, $user);

            return $locked->refresh();
        });
    }
}

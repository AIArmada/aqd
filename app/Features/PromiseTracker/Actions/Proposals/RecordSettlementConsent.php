<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Proposals;

use App\Features\PromiseTracker\Actions\Data\RecordSettlementConsentData;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ProposalConsentLevel;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\ProposalConsent;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ProposalLifecycle;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use App\Features\PromiseTracker\Persistence\SettlementConsents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class RecordSettlementConsent
{
    public function __construct(
        private readonly SettlementConsents $consents,
        private readonly ProposalLifecycle $lifecycle,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(User $user, RecordProposal $proposal, RecordSettlementConsentData $data): ProposalConsent
    {
        $proposal->loadMissing('record.profile', 'obligation.record.profile');
        Gate::forUser($user)->authorize('recordMovement', $proposal->obligation);

        $this->lifecycle->expireIfStale($proposal, $user);

        return DB::transaction(function () use ($user, $proposal, $data): ProposalConsent {
            $lockedRecord = $this->writeLock->record((string) $proposal->record_id);
            $lockedRecord->loadMissing('profile');
            $locked = RecordProposal::query()->where('record_id', $lockedRecord->getKey())->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();
            $locked->setRelation('record', $lockedRecord);
            Gate::forUser($user)->authorize('recordMovement', $locked->obligation);

            if ($locked->kind !== ProposalKind::TriPartySettlement) {
                throw ValidationException::withMessages(['proposal' => 'Only settlements record multi-party consent.']);
            }
            if ($locked->effectiveStatus() !== ProposalStatus::Sent) {
                throw ValidationException::withMessages(['proposal' => 'This proposal is not awaiting consent.']);
            }

            $party = Party::query()->where('profile_id', $lockedRecord->profile_id)->whereKey($data->partyId)->first();
            if (! $party instanceof Party) {
                throw ValidationException::withMessages(['party' => 'Choose a party from this profile.']);
            }

            $consent = $this->consents->record($locked, $party, $party->display_name, ProposalConsentLevel::RecordedAttestation, $data->note, $user, null);

            if ($this->consents->missing($locked) === []) {
                $actor = $locked->originatorUser;
                if (! $actor instanceof User) {
                    throw ValidationException::withMessages(['proposal' => 'This settlement cannot be applied.']);
                }
                $lockedObligation = $this->writeLock->obligation($locked->obligation);
                $lockedObligation->loadMissing('record.profile', 'moneySubject');
                $this->lifecycle->applyAccepted($locked, $lockedObligation, $actor, $party->display_name);
                $this->lifecycle->notifyProfile($lockedRecord, $locked, NotificationType::ProposalAccepted);
            }

            return $consent;
        });
    }
}

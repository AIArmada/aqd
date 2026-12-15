<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Actions\Data\ShareProposalResponseData;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ProposalConsentLevel;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\ProposalLifecycle;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use App\Features\PromiseTracker\Persistence\SettlementConsents;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class RespondToShareProposal
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly ProposalLifecycle $lifecycle,
        private readonly RecordWriteLock $writeLock,
        private readonly SettlementConsents $consents,
    ) {}

    public function handle(RecordShare $share, RecordProposal $proposal, ShareProposalResponseData $data, string $response): RecordProposal
    {
        if (! in_array($response, ['accept', 'decline'], true)) {
            throw new \InvalidArgumentException('Unsupported proposal response.');
        }

        $this->assertScoping($share, $proposal, $data);
        $this->lifecycle->expireIfStale($proposal);

        return DB::transaction(function () use ($share, $proposal, $data, $response): RecordProposal {
            $record = $this->writeLock->record((string) $share->record_id);
            $record->loadMissing('profile');
            $lockedShare = RecordShare::query()->active()->where('record_id', $record->getKey())->whereKey($share->getKey())->lockForUpdate()->firstOrFail();
            $this->lifecycle->assertGuestRecipient($lockedShare, $data->name);

            $locked = RecordProposal::query()
                ->where('record_id', $record->getKey())
                ->whereKey($proposal->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $locked->setRelation('record', $record);
            if ($locked->recipient_party_id === null || $locked->recipient_party_id !== $lockedShare->recipient_party_id) {
                throw ValidationException::withMessages(['share' => 'This invitation was not addressed to you for this proposal.']);
            }
            $originatorShare = $locked->originatorShare;
            if ($originatorShare !== null && $lockedShare->recipient_party_id !== null && $originatorShare->recipient_party_id === $lockedShare->recipient_party_id) {
                throw ValidationException::withMessages(['proposal' => 'You cannot accept or decline your own proposal.']);
            }
            $lockedShare->requireVerifiedForAcceptance();
            if ($locked->effectiveStatus() !== ProposalStatus::Sent) {
                throw ValidationException::withMessages(['proposal' => 'This proposal is not awaiting a response.']);
            }

            if ($response === 'decline') {
                $this->lifecycle->markResponded($locked, ProposalStatus::Declined, $data->name);
                $this->activityLogger->record(
                    $record->profile,
                    null,
                    $locked,
                    'record_proposal_declined',
                    before: ['status' => ProposalStatus::Sent->value],
                    after: ['status' => ProposalStatus::Declined->value, 'kind' => $locked->kind->value, 'responded_name' => $data->name, 'via_share_id' => $lockedShare->getKey()],
                );
                $this->notifyProfile($record, $locked, NotificationType::ProposalDeclined);

                return $locked->refresh();
            }

            $lockedObligation = $this->writeLock->obligation($locked->obligation);
            $lockedObligation->loadMissing('record.profile', 'moneySubject');
            $actorUser = $locked->originatorUser ?? User::query()->whereKey($locked->originator_user_id)->first();
            if ($actorUser === null) {
                throw ValidationException::withMessages(['proposal' => 'This proposal cannot be applied.']);
            }
            if ($locked->kind === ProposalKind::TriPartySettlement) {
                $party = $this->consentParty($lockedShare, $locked);
                $this->consents->record($locked, $party, $data->name, ProposalConsentLevel::Verified, null, null, $lockedShare);
                if ($this->consents->missing($locked) !== []) {
                    return $locked->refresh();
                }
            }
            $this->lifecycle->applyAccepted($locked, $lockedObligation, $actorUser, $data->name);
            $this->notifyProfile($record, $locked, NotificationType::ProposalAccepted);

            return $locked->refresh();
        });
    }

    /**
     * Read-only scoping pass before any mutation (including expiry): the
     * share must be active on this record, addressed to this proposal's
     * recipient, and verified in this session.
     */
    private function assertScoping(RecordShare $share, RecordProposal $proposal, ShareProposalResponseData $data): void
    {
        $scopedShare = RecordShare::query()->active()->where('record_id', $share->record_id)->whereKey($share->getKey())->first();
        if ($scopedShare === null) {
            throw new ModelNotFoundException('Share not found.');
        }
        $this->lifecycle->assertGuestRecipient($scopedShare, $data->name);

        $scopedProposal = RecordProposal::query()->where('record_id', $share->record_id)->whereKey($proposal->getKey())->first();
        if ($scopedProposal === null || $scopedProposal->recipient_party_id === null || $scopedProposal->recipient_party_id !== $scopedShare->recipient_party_id) {
            throw ValidationException::withMessages(['share' => 'This invitation was not addressed to you for this proposal.']);
        }
        $originatorShare = $scopedProposal->originatorShare;
        if ($originatorShare !== null && $scopedShare->recipient_party_id !== null && $originatorShare->recipient_party_id === $scopedShare->recipient_party_id) {
            throw ValidationException::withMessages(['proposal' => 'You cannot accept or decline your own proposal.']);
        }
        $scopedShare->requireVerifiedForAcceptance();
    }

    private function notifyProfile(Record $record, RecordProposal $proposal, NotificationType $type): void
    {
        $this->lifecycle->notifyProfile($record, $proposal, $type);
    }

    private function consentParty(RecordShare $share, RecordProposal $proposal): Party
    {
        $proposal->loadMissing('record.profile');
        $party = Party::query()
            ->where('profile_id', $proposal->record->profile_id)
            ->whereKey((string) $share->recipient_party_id)
            ->first();

        if (! $party instanceof Party) {
            throw ValidationException::withMessages(['share' => 'This invitation is not addressed to a party in this settlement.']);
        }

        return $party;
    }
}

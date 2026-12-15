<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Data\ShareProposalResponseData;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ProposalOrigin;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\ProposalLifecycle;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class CounterShareProposal
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly ProposalLifecycle $lifecycle,
        private readonly RecordWriteLock $writeLock,
    ) {}

    public function handle(RecordShare $share, RecordProposal $proposal, ShareProposalResponseData $data, CreateRecordProposalData $counterData): RecordProposal
    {
        $this->assertScoping($share, $proposal, $data);
        $this->lifecycle->expireIfStale($proposal);

        return DB::transaction(function () use ($share, $proposal, $data, $counterData): RecordProposal {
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
                throw ValidationException::withMessages(['proposal' => 'You cannot counter your own proposal.']);
            }
            $lockedShare->requireVerifiedForAcceptance();
            if ($locked->effectiveStatus() !== ProposalStatus::Sent) {
                throw ValidationException::withMessages(['proposal' => 'This proposal is not awaiting a response.']);
            }

            $lockedObligation = $this->writeLock->obligation($locked->obligation);
            $lockedObligation->loadMissing('record.profile', 'moneySubject');

            $counter = $this->lifecycle->create(
                $record,
                $lockedObligation,
                ProposalOrigin::Guest,
                null,
                $lockedShare,
                $data->name,
                $counterData->withSend(true),
                $locked,
            );
            $this->lifecycle->markResponded($locked, ProposalStatus::CounterProposed, $data->name);
            $this->activityLogger->record(
                $record->profile,
                null,
                $locked,
                'record_proposal_countered',
                before: ['status' => ProposalStatus::Sent->value],
                after: ['status' => ProposalStatus::CounterProposed->value, 'counter_proposal_id' => $counter->getKey(), 'counter_version' => $counter->version, 'responded_name' => $data->name],
            );
            $this->lifecycle->notifyProfile($record, $counter, NotificationType::ProposalCountered);

            return $counter;
        });
    }

    /**
     * Read-only scoping pass before any mutation (including expiry).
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
            throw ValidationException::withMessages(['proposal' => 'You cannot counter your own proposal.']);
        }
        $scopedShare->requireVerifiedForAcceptance();
    }
}

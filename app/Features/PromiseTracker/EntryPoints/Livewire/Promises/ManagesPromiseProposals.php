<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Promises;

use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Proposals\CounterRecordProposal;
use App\Features\PromiseTracker\Actions\Proposals\CreateRecordProposal;
use App\Features\PromiseTracker\Actions\Proposals\RespondToRecordProposal;
use App\Features\PromiseTracker\Actions\Proposals\SendRecordProposal;
use App\Features\PromiseTracker\Actions\Proposals\WithdrawRecordProposal;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\RecordProposal;
use Illuminate\Support\Str;

trait ManagesPromiseProposals
{
    public string $proposalKind = 'due_date_extension';

    public string $proposalDueOn = '';

    public string $proposalUntilOn = '';

    public string $proposalAmount = '';

    public string $proposalCount = '3';

    public string $proposalFrequency = 'monthly';

    public string $proposalFirstDueOn = '';

    public string $proposalRationale = '';

    public string $proposalExpiresDays = '14';

    public bool $proposalSendNow = false;

    public ?string $counterForId = null;

    public string $proposalSubmissionKey = '';

    public function createProposal(CreateRecordProposal $createProposal): void
    {
        $obligation = $this->obligationForRecord($this->selectedObligationId);
        $createProposal->handle($this->user(), $obligation, $this->proposalData($obligation, $this->proposalSendNow), $this->proposalSubmissionKey !== '' ? $this->proposalSubmissionKey : $this->proposalSubmissionKey = (string) Str::uuid());
        $this->proposalSubmissionKey = (string) Str::uuid();
        $this->resetProposalForm();
        $this->record->refresh();
    }

    public function sendProposal(string $proposalId, SendRecordProposal $sendProposal): void
    {
        $sendProposal->handle($this->user(), $this->proposalForRecord($proposalId));
        $this->record->refresh();
    }

    public function withdrawProposal(string $proposalId, WithdrawRecordProposal $withdrawProposal): void
    {
        $withdrawProposal->handle($this->user(), $this->proposalForRecord($proposalId));
        $this->record->refresh();
    }

    public function acceptProposal(string $proposalId, RespondToRecordProposal $respond): void
    {
        $respond->handle($this->user(), $this->proposalForRecord($proposalId), 'accept');
        $this->record->refresh();
    }

    public function declineProposal(string $proposalId, RespondToRecordProposal $respond): void
    {
        $respond->handle($this->user(), $this->proposalForRecord($proposalId), 'decline');
        $this->record->refresh();
    }

    public function startCounterProposal(string $proposalId): void
    {
        abort_unless(Str::isUuid($proposalId), 404);
        $this->counterForId = $proposalId;
    }

    public function submitCounterProposal(string $proposalId, CounterRecordProposal $counter): void
    {
        $proposal = $this->proposalForRecord($proposalId);
        $obligation = $this->obligationForRecord((string) $proposal->obligation_id);
        $counter->handle($this->user(), $proposal, $this->proposalData($obligation, true));
        $this->counterForId = null;
        $this->resetProposalForm();
        $this->record->refresh();
    }

    private function proposalData(Obligation $obligation, bool $send): CreateRecordProposalData
    {
        $obligation->loadMissing('moneySubject');
        $input = [
            'kind' => $this->proposalKind,
            'rationale' => $this->proposalRationale !== '' ? $this->proposalRationale : null,
            'expiresInDays' => $this->proposalExpiresDays !== '' ? (int) $this->proposalExpiresDays : null,
            'send' => $send,
        ];
        $kind = ProposalKind::tryFrom($this->proposalKind);
        if ($kind === ProposalKind::DueDateExtension) {
            $input['dueOn'] = $this->proposalDueOn !== '' ? $this->proposalDueOn : null;
        } elseif ($kind === ProposalKind::Pause) {
            $input['untilOn'] = $this->proposalUntilOn !== '' ? $this->proposalUntilOn : null;
        } elseif ($kind === ProposalKind::PartialForgiveness) {
            $input['amount'] = $this->proposalAmount !== '' ? $this->proposalAmount : null;
            $input['currency'] = $obligation->moneySubject?->currency;
        } elseif ($kind === ProposalKind::RevisedInstalments) {
            $input['count'] = $this->proposalCount !== '' ? (int) $this->proposalCount : null;
            $input['frequency'] = $this->proposalFrequency;
            $input['firstDueOn'] = $this->proposalFirstDueOn !== '' ? $this->proposalFirstDueOn : null;
            $input['payDayOfMonth'] = null;
        }

        return CreateRecordProposalData::fromInput($input);
    }

    private function proposalForRecord(string $proposalId): RecordProposal
    {
        abort_unless(Str::isUuid($proposalId), 404);

        return $this->record->proposals()->whereKey($proposalId)->firstOrFail();
    }

    private function resetProposalForm(): void
    {
        $this->reset(['proposalDueOn', 'proposalUntilOn', 'proposalAmount', 'proposalFirstDueOn', 'proposalRationale', 'proposalSendNow']);
    }
}

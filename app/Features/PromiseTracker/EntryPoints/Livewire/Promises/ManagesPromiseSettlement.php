<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Promises;

use App\Features\PromiseTracker\Actions\Data\CompleteCommitmentData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\RecordQuantityReturnData;
use App\Features\PromiseTracker\Actions\Data\ReduceObligationData;
use App\Features\PromiseTracker\Actions\Data\ReopenCommitmentData;
use App\Features\PromiseTracker\Actions\Data\SettleObligationData;
use App\Features\PromiseTracker\Actions\Data\VoidMovementData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Money\VoidMovement;
use App\Features\PromiseTracker\Actions\Obligations\CompleteCommitment;
use App\Features\PromiseTracker\Actions\Obligations\DisputeObligation;
use App\Features\PromiseTracker\Actions\Obligations\ForgiveObligation;
use App\Features\PromiseTracker\Actions\Obligations\PauseObligation;
use App\Features\PromiseTracker\Actions\Obligations\ReopenCommitment;
use App\Features\PromiseTracker\Actions\Obligations\ResumeObligation;
use App\Features\PromiseTracker\Actions\Obligations\SettleObligation;
use App\Features\PromiseTracker\Actions\Obligations\WriteOffObligation;
use App\Features\PromiseTracker\Actions\Quantities\ReturnQuantity;
use App\Features\PromiseTracker\Actions\Shares\ResolveDispute;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\Obligation;
use Illuminate\Support\Str;

trait ManagesPromiseSettlement
{
    public string $partialAmount = '';

    public string $paymentOccurredOn = '';

    public string $movementNote = '';

    public string $forgiveAmount = '';

    public string $writeOffAmount = '';

    public string $quantityReturn = '';

    public string $quantityReturnedOn = '';

    public string $completedOn = '';

    public string $completionNote = '';

    public string $reopenReason = '';

    public string $voidReason = 'Recorded in error';

    public string $paymentSubmissionKey = '';

    public string $forgiveSubmissionKey = '';

    public string $writeOffSubmissionKey = '';

    public string $quantitySubmissionKey = '';

    public string $settleSubmissionKey = '';

    /** @var array<string, string> */
    public array $voidSubmissionKeys = [];

    public function pauseObligation(string $obligationId, PauseObligation $pauseObligation): void
    {
        $pauseObligation->handle($this->user(), $this->obligationForRecord($obligationId));
        $this->record->refresh();
    }

    public function resumeObligation(string $obligationId, ResumeObligation $resumeObligation): void
    {
        $resumeObligation->handle($this->user(), $this->obligationForRecord($obligationId));
        $this->record->refresh();
    }

    public function disputeObligation(string $obligationId, DisputeObligation $disputeObligation): void
    {
        $disputeObligation->handle($this->user(), $this->obligationForRecord($obligationId));
        $this->record->refresh();
    }

    public function resolveDispute(string $obligationId, ResolveDispute $resolveDispute): void
    {
        $resolveDispute->handle($this->user(), $this->obligationForRecord($obligationId));
        $this->record->refresh();
    }

    public function forgiveBalance(ForgiveObligation $forgiveObligation): void
    {
        $obligation = $this->moneyObligation();
        $forgiveObligation->handle($this->user(), $obligation, ReduceObligationData::fromInput([
            'amount' => $this->forgiveAmount,
            'note' => $this->movementNote,
        ], (string) $obligation->requireMoneySubject()->currency), $this->submissionKeyFor('forgiveSubmissionKey'));
        $this->forgiveSubmissionKey = (string) Str::uuid();
        $this->forgiveAmount = '';
        $this->movementNote = '';
        $this->record->refresh();
    }

    public function writeOffBalance(WriteOffObligation $writeOffObligation): void
    {
        $obligation = $this->moneyObligation();
        $writeOffObligation->handle($this->user(), $obligation, ReduceObligationData::fromInput([
            'amount' => $this->writeOffAmount,
            'note' => $this->movementNote,
        ], (string) $obligation->requireMoneySubject()->currency), $this->submissionKeyFor('writeOffSubmissionKey'));
        $this->writeOffSubmissionKey = (string) Str::uuid();
        $this->writeOffAmount = '';
        $this->movementNote = '';
        $this->record->refresh();
    }

    public function recordPartial(RecordMoneyMovement $recordMovement, OutstandingBalance $outstandingBalance): void
    {
        $obligation = $this->moneyObligation();
        $currency = (string) $obligation->requireMoneySubject()->currency;

        $user = $this->user();
        $data = RecordMovementData::settlementFromInput([
            'amount' => $this->partialAmount,
            'note' => $this->movementNote,
            'occurredOn' => $this->paymentOccurredOn,
        ], $currency, today($this->profile->timezone)->toDateString());
        $recordMovement->handle($user, $obligation, $data, $this->submissionKeyFor('paymentSubmissionKey'));
        $this->paymentSubmissionKey = (string) Str::uuid();
        $outstandingBalance->forget($obligation);
        $this->partialAmount = '';
        $this->paymentOccurredOn = today($this->profile->timezone)->toDateString();
        $this->movementNote = '';
        $this->record->refresh();
    }

    public function recordQuantityReturn(ReturnQuantity $returnQuantity): void
    {
        $user = $this->user();
        $returnQuantity->handle($user, $this->quantityObligation(), RecordQuantityReturnData::fromInput([
            'quantity' => $this->quantityReturn,
            'returnedOn' => $this->quantityReturnedOn,
            'note' => $this->movementNote,
        ]), $this->submissionKeyFor('quantitySubmissionKey'));
        $this->quantitySubmissionKey = (string) Str::uuid();
        $this->quantityReturn = '';
        $this->movementNote = '';
        $this->quantityReturnedOn = today($this->profile->timezone)->toDateString();
        $this->resetValidation(['quantity', 'returnedOn', 'note']);
        $this->record->refresh();
    }

    public function markSettled(SettleObligation $settleObligation): void
    {
        $user = $this->user();
        $settleObligation->handle($user, $this->moneyObligation(), SettleObligationData::fromInput([
            'note' => $this->movementNote,
        ]), $this->submissionKeyFor('settleSubmissionKey'));
        $this->settleSubmissionKey = (string) Str::uuid();
        $this->movementNote = '';
        $this->record->refresh();
    }

    public function completeCommitment(CompleteCommitment $completeCommitment): void
    {
        $user = $this->user();
        $completeCommitment->handle($user, $this->commitmentObligation(), CompleteCommitmentData::fromInput([
            'completedOn' => $this->completedOn,
            'note' => $this->completionNote,
        ]));
        $this->completionNote = '';
        $this->completedOn = today($this->profile->timezone)->toDateString();
        $this->resetValidation(['completedOn', 'commitment', 'note']);
        $this->record->refresh();
    }

    public function reopenCommitment(ReopenCommitment $reopenCommitment): void
    {
        $user = $this->user();
        $reopenCommitment->handle($user, $this->commitmentObligation(), ReopenCommitmentData::fromInput([
            'reason' => $this->reopenReason,
        ]));
        $this->reopenReason = '';
        $this->completedOn = today($this->profile->timezone)->toDateString();
        $this->resetValidation(['reason', 'commitment']);
        $this->record->refresh();
    }

    public function voidMovement(string $movementId, VoidMovement $voidMovement): void
    {
        abort_unless(Str::isUuid($movementId), 404);
        $movement = $this->moneyObligation()->moneyMovements()->whereKey($movementId)->firstOrFail();
        $user = $this->user();
        $voidMovement->handle($user, $movement, VoidMovementData::fromInput(['reason' => $this->voidReason]), $this->voidSubmissionKeys[$movementId] ??= (string) Str::uuid());
        $this->voidSubmissionKeys[$movementId] = (string) Str::uuid();
        $this->voidReason = 'Recorded in error';
        $this->record->refresh();
    }

    private function submissionKeyFor(string $property): string
    {
        $value = match ($property) {
            'paymentSubmissionKey' => $this->paymentSubmissionKey,
            'forgiveSubmissionKey' => $this->forgiveSubmissionKey,
            'writeOffSubmissionKey' => $this->writeOffSubmissionKey,
            'quantitySubmissionKey' => $this->quantitySubmissionKey,
            'settleSubmissionKey' => $this->settleSubmissionKey,
            default => '',
        };

        if ($value !== '') {
            return $value;
        }

        $value = (string) Str::uuid();
        switch ($property) {
            case 'paymentSubmissionKey':
                $this->paymentSubmissionKey = $value;
                break;
            case 'forgiveSubmissionKey':
                $this->forgiveSubmissionKey = $value;
                break;
            case 'writeOffSubmissionKey':
                $this->writeOffSubmissionKey = $value;
                break;
            case 'quantitySubmissionKey':
                $this->quantitySubmissionKey = $value;
                break;
            case 'settleSubmissionKey':
                $this->settleSubmissionKey = $value;
                break;
        }

        return $value;
    }

    private function quantityObligation(): Obligation
    {
        return $this->record->obligations()
            ->whereKey($this->selectedObligationId)
            ->where('subject_type', SubjectType::Quantity->value)
            ->with('quantitySubject')
            ->firstOrFail();
    }

    private function commitmentObligation(): Obligation
    {
        return $this->record->obligations()
            ->whereKey($this->selectedObligationId)
            ->where('subject_type', SubjectType::Commitment->value)
            ->with('commitmentSubject')
            ->firstOrFail();
    }
}

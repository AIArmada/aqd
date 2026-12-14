<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Promises;

use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Actions\Data\CompleteCommitmentData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\RecordQuantityReturnData;
use App\Features\PromiseTracker\Actions\Data\ReduceObligationData;
use App\Features\PromiseTracker\Actions\Data\ReopenCommitmentData;
use App\Features\PromiseTracker\Actions\Data\SaveNoteData;
use App\Features\PromiseTracker\Actions\Data\SetRecordVisibilityData;
use App\Features\PromiseTracker\Actions\Data\SettleObligationData;
use App\Features\PromiseTracker\Actions\Data\UpdatePromiseDetailsData;
use App\Features\PromiseTracker\Actions\Data\VoidMovementData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Money\VoidMovement;
use App\Features\PromiseTracker\Actions\Obligations\AddObligation;
use App\Features\PromiseTracker\Actions\Obligations\CompleteCommitment;
use App\Features\PromiseTracker\Actions\Obligations\DisputeObligation;
use App\Features\PromiseTracker\Actions\Obligations\ForgiveObligation;
use App\Features\PromiseTracker\Actions\Obligations\PauseObligation;
use App\Features\PromiseTracker\Actions\Obligations\ReopenCommitment;
use App\Features\PromiseTracker\Actions\Obligations\ResumeObligation;
use App\Features\PromiseTracker\Actions\Obligations\SettleObligation;
use App\Features\PromiseTracker\Actions\Obligations\WriteOffObligation;
use App\Features\PromiseTracker\Actions\Quantities\ReturnQuantity;
use App\Features\PromiseTracker\Actions\Records\ArchiveRecord;
use App\Features\PromiseTracker\Actions\Records\DeleteRecord;
use App\Features\PromiseTracker\Actions\Records\RestoreRecord;
use App\Features\PromiseTracker\Actions\Records\SaveNote;
use App\Features\PromiseTracker\Actions\Records\SetRecordVisibility;
use App\Features\PromiseTracker\Actions\Records\UpdatePromiseDetails;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Actions\Shares\ResolveDispute;
use App\Features\PromiseTracker\Actions\Shares\RevokeRecordShare;
use App\Features\PromiseTracker\Domain\Communication\MessageTemplates;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\ReminderChannel;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\LargestRemainderAllocator;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Presenters\HijriDatePresenter;
use App\Features\PromiseTracker\Domain\Queries\BalanceBreakdown;
use App\Features\PromiseTracker\Domain\Queries\ChargeSchedulePreview;
use App\Features\PromiseTracker\Domain\Queries\ChargeTermsHash;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\Queries\OutstandingQuantity;
use App\Features\PromiseTracker\Domain\Queries\PromiseShowData;
use App\Features\PromiseTracker\Domain\Queries\RecordActivity;
use App\Features\PromiseTracker\Domain\Queries\RecordStatusQuery;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Instalment;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

final class Show extends Component
{
    use ManagesPromiseCharges, ManagesPromiseEvidence, ManagesPromiseParticipants, ManagesPromiseSchedule;
    use WithFileUploads;

    public FinancialProfile $profile;

    public Record $record;

    #[Locked]
    public string $selectedObligationId;

    public bool $editingDetails = false;

    public string $promiseTitle = '';

    public ?string $promiseDueOn = null;

    public string $partialAmount = '';

    public string $paymentOccurredOn = '';

    public string $movementNote = '';

    public string $recordNote = '';

    public RecordVisibility $visibility = RecordVisibility::Shared;

    public string $forgiveAmount = '';

    public string $writeOffAmount = '';

    #[Locked]
    public string $shareUrl = '';

    #[Locked]
    public ?string $createdShareId = null;

    public string $quantityReturn = '';

    public string $quantityReturnedOn = '';

    public string $completedOn = '';

    public string $completionNote = '';

    public string $reopenReason = '';

    public string $partDirection = Direction::Payable->value;

    public string $partSubjectType = SubjectType::Money->value;

    public string $partAmount = '';

    public string $partQuantityName = '';

    public string $partQuantityTotal = '';

    public string $partQuantityUnit = '';

    public bool $partIsFractionable = false;

    public string $partDoneCriteria = '';

    public ?string $partDueOn = null;

    public string $partNote = '';

    public string $messageTemplate = 'balance_update';

    public string $messageLocale = 'en';

    public string $voidReason = 'Recorded in error';

    public function mount(FinancialProfile $profile, Record $record): void
    {
        abort_unless($record->profile_id === $profile->getKey() && Gate::allows('view', $record), 404);
        $this->profile = $profile;
        $this->record = $record;
        $this->messageLocale = app()->getLocale() === 'ms' ? 'ms' : 'en';
        $requestedPart = request()->query('part');
        abort_unless($requestedPart === null || (is_string($requestedPart) && Str::isUuid($requestedPart)), 404);
        $this->selectedObligationId = (string) ($requestedPart === null
            ? $record->obligations()->firstOrFail()->getKey()
            : $this->obligationForRecord($requestedPart)->getKey());
        $this->recordNote = (string) ($record->note ?? '');
        $this->visibility = $record->visibility;
        $this->promiseTitle = $record->title;
        $this->promiseDueOn = $this->selectedObligation()->due_on?->toDateString();
        $this->paymentOccurredOn = today($profile->timezone)->toDateString();
        $this->quantityReturnedOn = $this->paymentOccurredOn;
        $this->completedOn = $this->paymentOccurredOn;
        $this->reminderDate = today($this->profile->timezone)->addDay()->toDateString();
        $this->instalmentFirstDueOn = today($this->profile->timezone)->addMonthNoOverflow()->toDateString();
        $this->manualChargeOccurredOn = today($this->profile->timezone)->toDateString();
        $this->loadChargeForm();
        foreach ($record->obligations()->with('shares')->get() as $obligation) {
            $this->shareRows[$obligation->getKey()] = array_values($obligation->shares
                ->sortBy('party_id')
                ->map(static fn ($share): array => [
                    'partyId' => (string) $share->party_id,
                    'percentage' => intdiv((int) $share->share_bps, 100).'.'.str_pad((string) ((int) $share->share_bps % 100), 2, '0', STR_PAD_LEFT),
                ])
                ->values()
                ->all());
        }
    }

    public function selectObligation(string $obligationId): void
    {
        abort_unless(Gate::allows('view', $this->record), 404);
        $obligation = $this->obligationForRecord($obligationId);
        if ($this->selectedObligationId === $obligationId) {
            return;
        }

        $this->selectedObligationId = $obligationId;
        $this->reset([
            'editingDetails', 'partialAmount', 'movementNote', 'forgiveAmount', 'writeOffAmount',
            'quantityReturn', 'completionNote', 'reopenReason', 'manualChargeEntry', 'manualChargeAmount',
            'manualChargeNote', 'instalmentCount', 'instalmentFrequency', 'instalmentPayDayOfMonth',
            'reminderChannel', 'messageTemplate', 'voidReason', 'evidenceFile', 'evidenceLinkUrl',
            'evidenceCategory', 'evidenceMovementId', 'evidenceReturnId', 'showEvidenceForm',
        ]);
        $this->promiseTitle = $this->record->title;
        $this->promiseDueOn = $obligation->due_on?->toDateString();
        $this->paymentOccurredOn = today($this->profile->timezone)->toDateString();
        $this->quantityReturnedOn = $this->paymentOccurredOn;
        $this->completedOn = $this->paymentOccurredOn;
        $this->manualChargeOccurredOn = $this->paymentOccurredOn;
        $this->reminderDate = today($this->profile->timezone)->addDay()->toDateString();
        $this->instalmentFirstDueOn = today($this->profile->timezone)->addMonthNoOverflow()->toDateString();
        $this->resetValidation();
        $this->loadChargeForm();
    }

    public function saveVisibility(SetRecordVisibility $setRecordVisibility): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $this->record = $setRecordVisibility->handle($user, $this->record, SetRecordVisibilityData::fromInput([
            'visibility' => $this->visibility->value,
        ]));
    }

    public function createShare(CreateRecordShare $createRecordShare): void
    {
        $result = $createRecordShare->handle($this->user(), $this->record, CreateRecordShareData::fromInput([]));
        $this->shareUrl = route('shares.show', ['token' => $result['token']]);
        $this->createdShareId = (string) $result['share']->getKey();
        $this->record->refresh();
    }

    public function revokeShare(string $shareId, RevokeRecordShare $revokeRecordShare): void
    {
        abort_unless(Str::isUuid($shareId), 404);
        $share = $this->record->shares()->whereKey($shareId)->firstOrFail();
        $revokeRecordShare->handle($this->user(), $share);
        $this->record->refresh();
    }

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
        ], (string) $obligation->requireMoneySubject()->currency));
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
        ], (string) $obligation->requireMoneySubject()->currency));
        $this->writeOffAmount = '';
        $this->movementNote = '';
        $this->record->refresh();
    }

    public function saveNote(SaveNote $saveNote): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $this->record = $saveNote->handle($user, $this->record, SaveNoteData::fromInput([
            'note' => $this->recordNote,
        ]));
    }

    public function beginEditingDetails(): void
    {
        Gate::authorize('update', $this->record);
        $this->promiseTitle = $this->record->title;
        $this->promiseDueOn = $this->selectedObligation()->due_on?->toDateString();
        $this->editingDetails = true;
    }

    public function updateDetails(UpdatePromiseDetails $updatePromiseDetails): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $this->record = $updatePromiseDetails->handle($user, $this->record, UpdatePromiseDetailsData::fromInput([
            'recordId' => $this->record->getKey(),
            'obligationId' => $this->selectedObligation()->getKey(),
            'title' => $this->promiseTitle,
            'dueOn' => $this->promiseDueOn,
        ]));
        $this->editingDetails = false;
        $this->record->load('obligations');
    }

    public function delete(DeleteRecord $deleteRecord): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $deleteRecord->handle($user, $this->record);
        $this->redirectRoute('promises.index', ['profile' => $this->profile], navigate: true);
    }

    public function restart(DeleteRecord $deleteRecord, PromiseShowData $promiseShowData): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('view', $this->record);
        $prefill = $promiseShowData->prefill($this->record, $this->selectedObligationId);
        $deleteRecord->handle($user, $this->record, $this->selectedObligationId);
        session()->flash('promise-prefill.'.$user->getKey().'.'.$this->profile->getKey(), $prefill);
        $this->redirectRoute('promises.create', ['profile' => $this->profile], navigate: true);
    }

    public function addAnotherLikeThis(PromiseShowData $promiseShowData): void
    {
        Gate::authorize('createObligation', $this->profile);
        Gate::authorize('view', $this->record);
        session()->flash('promise-prefill.'.$this->user()->getKey().'.'.$this->profile->getKey(), $promiseShowData->prefill($this->record, $this->selectedObligationId));
        $this->redirectRoute('promises.create', ['profile' => $this->profile], navigate: true);
    }

    public function archive(ArchiveRecord $archiveRecord): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $this->record = $archiveRecord->handle($user, $this->record);
    }

    public function restore(RestoreRecord $restoreRecord): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $this->record = $restoreRecord->handle($user, $this->record);
    }

    public function recordPartial(RecordMoneyMovement $recordMovement, OutstandingBalance $outstandingBalance): void
    {
        $obligation = $this->moneyObligation();
        $currency = (string) $obligation->requireMoneySubject()->currency;

        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $data = RecordMovementData::settlementFromInput([
            'amount' => $this->partialAmount,
            'note' => $this->movementNote,
            'occurredOn' => $this->paymentOccurredOn,
        ], $currency, today($this->profile->timezone)->toDateString());
        $recordMovement->handle($user, $obligation, $data);
        $outstandingBalance->forget($obligation);
        $this->partialAmount = '';
        $this->paymentOccurredOn = today($this->profile->timezone)->toDateString();
        $this->movementNote = '';
        $this->record->refresh();
    }

    public function recordQuantityReturn(ReturnQuantity $returnQuantity): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $returnQuantity->handle($user, $this->quantityObligation(), RecordQuantityReturnData::fromInput([
            'quantity' => $this->quantityReturn,
            'returnedOn' => $this->quantityReturnedOn,
            'note' => $this->movementNote,
        ]));
        $this->quantityReturn = '';
        $this->movementNote = '';
        $this->quantityReturnedOn = today($this->profile->timezone)->toDateString();
        $this->resetValidation(['quantity', 'returnedOn', 'note']);
        $this->record->refresh();
    }

    public function markSettled(SettleObligation $settleObligation): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $settleObligation->handle($user, $this->moneyObligation(), SettleObligationData::fromInput([
            'note' => $this->movementNote,
        ]));
        $this->movementNote = '';
        $this->record->refresh();
    }

    public function completeCommitment(CompleteCommitment $completeCommitment): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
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
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $reopenCommitment->handle($user, $this->commitmentObligation(), ReopenCommitmentData::fromInput([
            'reason' => $this->reopenReason,
        ]));
        $this->reopenReason = '';
        $this->completedOn = today($this->profile->timezone)->toDateString();
        $this->resetValidation(['reason', 'commitment']);
        $this->record->refresh();
    }

    public function addObligation(AddObligation $addObligation): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $addObligation->handle($user, $this->record, AddObligationData::fromInput([
            'direction' => $this->partDirection,
            'subjectType' => $this->partSubjectType,
            'amount' => $this->partAmount,
            'quantityName' => $this->partQuantityName,
            'quantityTotal' => $this->partQuantityTotal,
            'quantityUnit' => $this->partQuantityUnit,
            'isFractionable' => $this->partIsFractionable,
            'doneCriteria' => $this->partDoneCriteria,
            'dueOn' => $this->partDueOn,
            'note' => $this->partNote,
        ], (string) $this->profile->base_currency));
        $this->reset([
            'partAmount', 'partQuantityName', 'partQuantityTotal', 'partQuantityUnit',
            'partDoneCriteria', 'partDueOn', 'partNote',
        ]);
        $this->partDirection = Direction::Payable->value;
        $this->partSubjectType = SubjectType::Money->value;
        $this->partIsFractionable = false;
        $this->record->refresh();
    }

    public function requestPauseMessage(): void
    {
        Gate::authorize('update', $this->record);
        $this->messageTemplate = 'hardship_request';
    }

    public function voidMovement(string $movementId, VoidMovement $voidMovement): void
    {
        abort_unless(Str::isUuid($movementId), 404);
        $movement = $this->moneyObligation()->moneyMovements()->whereKey($movementId)->firstOrFail();
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $voidMovement->handle($user, $movement, VoidMovementData::fromInput(['reason' => $this->voidReason]));
        $this->voidReason = 'Recorded in error';
        $this->record->refresh();
    }

    public function render(
        OutstandingBalance $outstandingBalance,
        OutstandingQuantity $outstandingQuantity,
        PromiseShowData $promiseShowData,
        RecordActivity $recordActivity,
        RecordStatusQuery $recordStatus,
        BalanceBreakdown $balanceBreakdown,
        ChargeSchedulePreview $chargeSchedulePreview,
        ChargeTermsHash $chargeTermsHash,
        MessageTemplates $messageTemplates,
        LargestRemainderAllocator $shareAllocator,
        HijriDatePresenter $hijriDatePresenter,
    ): View {
        abort_unless($this->record->profile_id === $this->profile->getKey() && Gate::allows('view', $this->record), 404);

        $obligations = $promiseShowData->obligations($this->record);
        $this->record->loadMissing('attachments', 'partyLinks.party');
        $obligation = $obligations->first(fn (Obligation $part): bool => $part->getKey() === $this->selectedObligationId);
        abort_unless($obligation instanceof Obligation, 404);
        $hijriDueDates = [];
        if ($this->profile->show_hijri) {
            foreach ($obligations as $part) {
                if ($part->due_on !== null) {
                    $hijriDueDates[$part->getKey()] = $hijriDatePresenter->format($part->due_on);
                }
            }
        }
        $chargeObligation = $obligation->subject_type === SubjectType::Money ? $obligation : null;
        $moneyBalances = $outstandingBalance->forObligations(
            $obligations->filter(static fn (Obligation $part): bool => $part->subject_type === SubjectType::Money)->values(),
        );
        $balances = $moneyBalances[(string) $obligation->getKey()] ?? [];
        $quantityPosition = $obligation->subject_type === SubjectType::Quantity
            ? $outstandingQuantity->forObligation($obligation)
            : null;
        $positions = $obligation->subject_type === SubjectType::Money
            ? $promiseShowData->positions($obligation, $balances)
            : [];
        $shareAmounts = [];
        foreach ($obligations as $part) {
            if ($part->shares->isEmpty() || $part->subject_type !== SubjectType::Money || $part->moneySubject === null) {
                continue;
            }
            $shareAmounts[$part->getKey()] = $shareAllocator->allocate(
                abs($moneyBalances[(string) $part->getKey()][$part->moneySubject->currency] ?? 0),
                array_values($part->shares->sortBy('party_id')->map(static fn ($share): array => [
                    'party_id' => (string) $share->party_id,
                    'share_bps' => (int) $share->share_bps,
                ])->values()->all()),
            );
        }
        $balanceBreakdowns = $chargeObligation instanceof Obligation
            ? $balanceBreakdown->forObligation($chargeObligation)
            : [];
        $chargeTerms = $chargeObligation?->chargeTerms;
        $chargeTermsAttested = false;
        $chargeTermsGuardedAccrual = false;
        $chargeTermsGuardedPenalty = false;
        $chargePreview = [];
        $proposedCharges = collect();
        $message = ['templates' => [], 'selected' => '', 'message' => '', 'whatsAppUrl' => null];
        if ($this->createdShareId !== null && (! Gate::allows('createShare', $this->record) || ! $this->record->shares()->active()->whereKey($this->createdShareId)->exists())) {
            $this->reset(['shareUrl', 'createdShareId']);
        }
        $instalments = $chargeObligation instanceof Obligation
            ? $chargeObligation->instalments()->with('allocations')->get()
            : collect();
        $instalmentTotal = Money::sumMinor($instalments->map(static fn (Instalment $instalment): int => $instalment->amount_minor));
        $instalmentPaid = Money::sumMinor($instalments->map(static fn (Instalment $instalment): int => $instalment->paid_minor));
        $canRegenerateInstalments = $instalments->isNotEmpty()
            && $chargeObligation?->status === ObligationStatus::Open
            && $instalments->every(static fn ($instalment): bool => $instalment->paid_minor === 0 && $instalment->allocations->isEmpty());

        if ($chargeObligation instanceof Obligation && $chargeObligation->moneySubject !== null) {
            if (Gate::allows('update', $this->record)) {
                $message = $messageTemplates->preview(
                    $this->messageLocale,
                    $this->messageTemplate,
                    $this->record,
                    $chargeObligation,
                    $this->shareUrl === '' ? null : $this->shareUrl,
                );
                $this->messageTemplate = $message['selected'] === '' ? 'balance_update' : $message['selected'];
            }

            $chargeTermsGuardedAccrual = $this->profile->interest_free_mode
                && $chargeTerms instanceof ObligationChargeTerm
                && ($chargeTerms->kind === 'interest'
                    || ($chargeTerms->kind === 'profit' && $chargeTerms->basis !== 'fixed_total'));
            $chargeTermsGuardedPenalty = $this->profile->interest_free_mode
                && $chargeTerms instanceof ObligationChargeTerm
                && $chargeTerms->penalty_kind === 'percent_of_overdue';

            if ($chargeTerms instanceof ObligationChargeTerm) {
                $currentTermsHash = $chargeTermsHash->forObligation($chargeObligation);
                $chargeTermsAttested = $chargeTermsHash->isAttested($chargeTerms, $currentTermsHash);
            }

            $proposedCharges = $chargeObligation->moneyMovements->where('status', MovementStatus::Proposed)->values();
            if (Gate::allows('update', $this->record)) {
                $chargePreview = $chargeSchedulePreview->forDraft(
                    $chargeObligation,
                    $this->chargeInput(),
                    now($this->profile->timezone),
                );
            }
        }

        return view('livewire.promises.show', [
            'obligation' => $obligation,
            'positions' => $positions,
            'settlementLabel' => $obligation->direction->forBalance($balances[$obligation->moneySubject->currency ?? ''] ?? 0) === Direction::Receivable
                ? __('promises.record_collection')
                : __('promises.record_payment'),
            'quantityPosition' => $quantityPosition,
            'obligations' => $obligations,
            'movements' => $obligation->moneyMovements,
            'chargeObligation' => $chargeObligation,
            'chargeTerms' => $chargeTerms,
            'chargeTermsAttested' => $chargeTermsAttested,
            'chargeTermsGuardedAccrual' => $chargeTermsGuardedAccrual,
            'chargeTermsGuardedPenalty' => $chargeTermsGuardedPenalty,
            'chargePreview' => $chargePreview,
            'proposedCharges' => $proposedCharges,
            'balanceBreakdowns' => $balanceBreakdowns,
            'returns' => $obligation->quantityReturns,
            'activities' => $recordActivity->forRecord($this->record),
            'recordStatus' => $recordStatus->fromStatuses($obligations->pluck('status')),
            'shares' => $this->record->shares()->latest('created_at')->get(),
            'canDeleteRecord' => $this->record->canBeDeleted(),
            'canRestartRecord' => $obligations->count() === 1,
            'messagePreview' => $message['message'],
            'whatsAppUrl' => $message['whatsAppUrl'],
            'messageTemplates' => $message['templates'],
            'reminderChannels' => ReminderChannel::cases(),
            'instalments' => $instalments,
            'instalmentTotal' => $instalmentTotal,
            'instalmentPaid' => $instalmentPaid,
            'canRegenerateInstalments' => $canRegenerateInstalments,
            'shareAmounts' => $shareAmounts,
            'shareParties' => $this->profile->parties()->inNamespace($this->record->visibility->partyOwnerId($this->user()->getKey()))->where('status', 'active')->orderBy('display_name')->get(),
            'guarantors' => $this->record->partyLinks->where('role', PartyRole::Guarantor),
            'hijriDueDates' => $hijriDueDates,
        ])->layout('layouts.app', ['title' => $this->record->title]);
    }

    private function moneyObligation(): Obligation
    {
        return $this->record->obligations()
            ->whereKey($this->selectedObligationId)
            ->where('subject_type', SubjectType::Money->value)
            ->with('moneySubject')
            ->firstOrFail();
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function selectedObligation(): Obligation
    {
        return $this->obligationForRecord($this->selectedObligationId);
    }

    private function obligationForRecord(string $obligationId): Obligation
    {
        abort_unless(Str::isUuid($obligationId), 404);

        return $this->record->obligations()->whereKey($obligationId)->firstOrFail();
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

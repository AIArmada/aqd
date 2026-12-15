<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Promises;

use App\Features\PromiseTracker\Domain\Communication\MessageTemplates;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ReminderChannel;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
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
use App\Features\PromiseTracker\Domain\Queries\RemainingShareAmounts;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Instalment;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SettlementConsents;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

final class Show extends Component
{
    use ManagesPromiseCharges, ManagesPromiseDetails, ManagesPromiseEvidence, ManagesPromiseParticipants, ManagesPromiseProposals, ManagesPromiseSchedule, ManagesPromiseSettlement, ManagesPromiseSharing;
    use WithFileUploads;

    public FinancialProfile $profile;

    public Record $record;

    #[Locked]
    public string $selectedObligationId;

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
        RemainingShareAmounts $remainingShareAmounts,
        HijriDatePresenter $hijriDatePresenter,
        SettlementConsents $settlementConsents,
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
        $shareAmounts = $remainingShareAmounts->forObligations($obligations);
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
            'shares' => $this->record->shares()->with('accountLinks.user:id,email')->latest('created_at')->get(),
            'shareRecipients' => $this->record->partyLinks()
                ->where('role', PartyRole::Counterparty->value)
                ->with('party.contacts')
                ->orderByDesc('is_primary')
                ->orderBy('id')
                ->get()
                ->map(static function ($link): array {
                    $email = $link->party?->contacts
                        ->filter(static fn ($contact): bool => filter_var(trim((string) $contact->value), FILTER_VALIDATE_EMAIL) !== false)
                        ->sortByDesc(static fn ($contact): int => (int) $contact->is_primary)
                        ->first()?->value;
                    $masked = null;
                    if (is_string($email) && str_contains($email, '@')) {
                        [$local, $domain] = explode('@', $email, 2);
                        $masked = mb_substr($local, 0, 1).'•••@'.$domain;
                    }

                    return [
                        'party_id' => (string) $link->party_id,
                        'name' => $link->party?->display_name,
                        'is_primary' => $link->is_primary,
                        'verification_available' => $masked !== null,
                        'email_masked' => $masked,
                    ];
                })->values()->all(),
            'proposals' => $proposals = $this->record->proposals()->latest('created_at')->limit(20)->get(),
            'proposalCandidates' => Obligation::query()
                ->where('subject_type', SubjectType::Money->value)
                ->whereHas('record', fn ($recordQuery) => $recordQuery->where('profile_id', $this->profile->getKey())->where('is_archived', false))
                ->with(['record' => fn ($recordQuery) => $recordQuery->select(['id', 'title']), 'moneySubject'])
                ->orderBy('record_id')
                ->orderBy('id')
                ->limit(50)
                ->get(),
            'settlementMissing' => $proposals->filter(static fn ($proposal): bool => $proposal->kind === ProposalKind::TriPartySettlement)
                ->mapWithKeys(function ($proposal) use ($settlementConsents): array {
                    $missingIds = $settlementConsents->missing($proposal);

                    return [(string) $proposal->getKey() => Party::query()->whereIn('id', array_filter($missingIds, static fn (string $id): bool => Str::isUuid($id)))
                        ->select(['id', 'display_name'])
                        ->get()
                        ->map(static fn (Party $party): array => ['party_id' => (string) $party->getKey(), 'name' => $party->display_name])
                        ->values()
                        ->all()];
                })->all(),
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
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\RecordShareAccountLink;
use App\Features\PromiseTracker\Models\User;

final readonly class RecordShareView
{
    public function __construct(
        private readonly MoneyBalanceQuery $moneyBalanceQuery,
        private readonly BalanceBreakdown $balanceBreakdown,
        private readonly AgreementSnapshot $agreementSnapshot,
    ) {}

    /** @return array<string, mixed> */
    public function forShare(RecordShare $share): array
    {
        $share->loadMissing('record');
        $record = $share->record;
        $snapshot = $this->agreementSnapshot->forRecord($record);
        $hash = $this->agreementSnapshot->hash($snapshot);
        $primaryCounterpartyId = $record->partyLinks->where('role', PartyRole::Counterparty)->where('is_primary', true)->first()?->party_id;
        $recipientIsCounterparty = $share->recipient_party_id !== null && $share->recipient_party_id === $primaryCounterpartyId;
        $profileName = (string) $record->profile->name;
        $disputedBalances = [];

        $terms = [];
        $balances = [];
        $breakdowns = [];
        $instalments = [];
        $movements = [];
        $returns = [];
        $breakdownsByObligation = $this->balanceBreakdown->forObligations($record->obligations);
        $balancesByObligation = $this->moneyBalanceQuery->forObligations(array_values($record->obligations->filter(static fn (Obligation $obligation): bool => $obligation->subject_type === SubjectType::Money)->map(static fn (Obligation $obligation): string => (string) $obligation->getKey())->all()));

        foreach ($record->obligations as $obligation) {
            if ($obligation->subject_type === SubjectType::Money) {
                foreach ($breakdownsByObligation[(string) $obligation->getKey()] ?? [] as $currency => $breakdown) {
                    $breakdowns[] = [
                        'obligation_title' => $obligation->title,
                        'currency' => (string) $currency,
                        'borrowed_minor' => (int) $breakdown['principal_in'],
                        'charges_minor' => (int) $breakdown['charges_in'],
                        'net_settled_minor' => (int) $breakdown['settled_total'],
                        'unpaid_principal_minor' => (int) $breakdown['unpaid_principal'],
                        'unpaid_charges_minor' => (int) $breakdown['unpaid_charges'],
                    ];
                }

                foreach ($obligation->instalments as $instalment) {
                    $instalments[] = [
                        'sequence' => (int) $instalment->sequence,
                        'due_on' => $instalment->due_on->format('d M Y'),
                        'amount_minor' => (int) $instalment->amount_minor,
                        'paid_minor' => (int) $instalment->paid_minor,
                        'currency' => $instalment->currency,
                        'status' => $instalment->status($record->profile->timezone)->value,
                    ];
                }
            }

            if ($obligation->chargeTerms !== null && $obligation->moneySubject !== null) {
                $terms[] = [
                    'obligation_title' => $obligation->title,
                    'mode' => $obligation->chargeTerms->mode,
                    'kind' => $obligation->chargeTerms->kind,
                    'rate' => $obligation->chargeTerms->rate,
                    'basis' => $obligation->chargeTerms->basis,
                    'period' => $obligation->chargeTerms->period,
                    'grace_days' => $obligation->chargeTerms->grace_days,
                    'cap_minor' => $obligation->chargeTerms->cap_minor,
                    'total_payable_minor' => $obligation->chargeTerms->total_payable_minor,
                    'penalty_kind' => $obligation->chargeTerms->penalty_kind,
                    'penalty_value' => $obligation->chargeTerms->penalty_value,
                    'allocation_order' => $obligation->chargeTerms->allocation_order,
                    'is_formal' => $obligation->chargeTerms->is_formal,
                    'fixed_total_agreed_upfront_at' => $obligation->chargeTerms->fixed_total_agreed_upfront_at,
                    'currency' => $obligation->moneySubject->currency,
                ];
            }

            foreach ($balancesByObligation[(string) $obligation->getKey()] ?? [] as $currency => $amount) {
                if ($amount !== 0) {
                    $row = [
                        'obligation_title' => $obligation->title,
                        'currency' => $currency,
                        'amount_minor' => abs($amount),
                        'direction' => $this->directionLabel($obligation->direction->forBalance($amount), $recipientIsCounterparty, $profileName),
                    ];
                    $balances[] = $row;
                    if ($obligation->status === ObligationStatus::Disputed) {
                        $disputedBalances[] = $row;
                    }
                }
            }

            foreach ($obligation->moneyMovements as $movement) {
                $movements[] = [
                    'title' => $obligation->title,
                    'entry' => $movement->entry->value,
                    'amount_minor' => $movement->amount_minor,
                    'currency' => $movement->currency,
                    'occurred_on' => $movement->occurred_on->format('d M Y'),
                ];
            }

            foreach ($obligation->quantityReturns as $return) {
                $returns[] = [
                    'title' => $obligation->title,
                    'quantity' => $return->quantity,
                    'occurred_on' => $return->occurred_on->format('d M Y'),
                ];
            }
        }

        return [
            'share' => [
                'disputed_at' => $share->disputed_at,
                'disputed_name' => $share->disputed_name,
                'disputed_aspect' => $share->disputed_aspect,
                'disputed_resolved_at' => $share->disputed_resolved_at,
                'acknowledged_at' => $share->acknowledged_at,
                'acknowledged_name' => $share->acknowledged_name,
                'verification_level' => $share->verification_level,
            ],
            'recipient' => [
                'name' => $share->recipient_name ?? $share->recipientParty?->display_name,
                'verification_level' => $share->verification_level,
                'verified_at' => $share->verified_at,
                'is_counterparty' => $recipientIsCounterparty,
            ],
            'record' => [
                'title' => $record->title,
                'obligations' => $record->obligations->map(fn (Obligation $obligation): array => [
                    'direction' => $this->directionLabel($obligation->direction, $recipientIsCounterparty, $profileName),
                    'status' => __('promises.statuses.'.$obligation->status->value),
                    'last_confirmed_on' => $obligation->moneyMovements->filter(fn (MoneyMovement $movement): bool => $movement->status->value === 'confirmed')->max('occurred_on')?->format('d M Y'),
                    'balance_stale' => $obligation->moneyMovements->isEmpty() || (bool) $obligation->moneyMovements->max('occurred_on')?->lt(now()->subDays(90)),
                ])->values()->all(),
            ],
            'guarantors' => $record->partyLinks
                ->where('role', PartyRole::Guarantor)
                ->map(static fn ($link): ?string => $link->party?->display_name)
                ->filter()
                ->values()
                ->all(),
            'account_link' => auth()->user() instanceof User
                ? RecordShareAccountLink::query()->where('record_share_id', $share->getKey())->where('user_id', auth()->id())->whereNull('revoked_at')->first()
                : null,
            'terms' => $terms,
            'agreement_hash' => $hash,
            'agreement' => $snapshot,
            'acknowledgement_current' => $share->acknowledged_hash !== null && $share->acknowledged_hash === $hash,
            'balances' => $balances,
            'disputed_balances' => $disputedBalances,
            'breakdowns' => $breakdowns,
            'instalments' => $instalments,
            'movements' => $movements,
            'returns' => $returns,
            'proposals' => RecordProposal::query()
                ->where('record_id', $record->getKey())
                ->latest('created_at')
                ->limit(10)
                ->get()
                ->map(fn (RecordProposal $proposal): array => [
                    'id' => $proposal->getKey(),
                    'kind' => $proposal->kind,
                    'status' => $proposal->effectiveStatus(),
                    'terms' => $proposal->terms,
                    'originator_name' => $proposal->originator_name,
                    'origin' => $proposal->origin,
                    'rationale' => $proposal->rationale,
                    'expires_at' => $proposal->expires_at->format('d M Y'),
                    'version' => $proposal->version,
                    'obligation_title' => $record->obligations->firstWhere('id', $proposal->obligation_id)?->title,
                    'actionable' => $proposal->effectiveStatus()->value === 'sent'
                        && ! ($proposal->origin->value === 'guest' && $proposal->originator_share_id !== null && $share->recipient_party_id !== null && $proposal->originatorShare?->recipient_party_id === $share->recipient_party_id),
                ])->values()->all(),
            'payment_options' => $record->obligations
                ->filter(static fn (Obligation $obligation): bool => $obligation->subject_type === SubjectType::Money && $obligation->moneySubject !== null && in_array($obligation->status, [ObligationStatus::Open, ObligationStatus::Paused], true))
                ->map(fn (Obligation $obligation): array => [
                    'id' => $obligation->getKey(),
                    'title' => $obligation->title,
                    'currency' => $obligation->moneySubject?->currency,
                    'financial_hash' => $this->agreementSnapshot->obligationDisputeHash($record, (string) $obligation->getKey(), $snapshot),
                ])->values()->all(),
            'shared_evidence' => Attachment::query()
                ->where('profile_id', $record->profile_id)
                ->where('is_shared', true)
                ->whereIn('quarantine_status', ['signature_checked', 'scan_clean'])
                ->latest('created_at')
                ->limit(50)
                ->get()
                ->filter(function (Attachment $file) use ($record): bool {
                    if (! $file->quarantine_status->isDownloadableFor($file->mime, $file->link_url !== null)) {
                        return false;
                    }
                    $parent = $file->attachable;

                    return ($parent instanceof Record && $parent->getKey() === $record->getKey())
                        || ($parent instanceof Obligation && $parent->record_id === $record->getKey())
                        || ($parent instanceof MoneyMovement && $parent->obligation->record_id === $record->getKey())
                        || ($parent instanceof QuantityReturn && $parent->obligation->record_id === $record->getKey());
                })
                ->map(static fn (Attachment $file): array => [
                    'id' => $file->getKey(),
                    'category' => $file->category,
                    'provenance' => $file->provenance,
                    'created_at' => $file->created_at->format('d M Y'),
                ])->values()->all(),
            'show_acknowledge_form' => ($share->disputed_at === null || $share->disputed_resolved_at !== null) && $share->acknowledged_hash !== $hash,
            'dispute_options' => ($share->disputed_at === null || $share->disputed_resolved_at !== null) ? $record->obligations
                ->filter(static fn (Obligation $obligation): bool => in_array($obligation->status, [ObligationStatus::Open, ObligationStatus::Paused], true))
                ->map(fn (Obligation $obligation): array => [
                    'id' => $obligation->getKey(),
                    'title' => $obligation->title,
                    'direction' => $this->directionLabel($obligation->direction, $recipientIsCounterparty, $profileName),
                    'subject' => __('promises.subjects.'.$obligation->subject_type->value),
                    'due_on' => $obligation->due_on?->format('d M Y'),
                    'dispute_hash' => $this->agreementSnapshot->obligationDisputeHash($record, (string) $obligation->getKey(), $snapshot),
                    'currency' => $obligation->moneySubject?->currency,
                ])->values()->all() : [],
        ];
    }

    private function directionLabel(Direction $direction, bool $recipientIsCounterparty = false, string $profileName = ''): string
    {
        if ($recipientIsCounterparty && $profileName !== '') {
            return match ($direction) {
                Direction::Payable => __('share.you_are_owed_by', ['name' => $profileName]),
                Direction::Receivable => __('share.you_owe', ['name' => $profileName]),
            };
        }

        return match ($direction) {
            Direction::Payable => __('share.recorded_payable'),
            Direction::Receivable => __('share.recorded_receivable'),
        };
    }
}

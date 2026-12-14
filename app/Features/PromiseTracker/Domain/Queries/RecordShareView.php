<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\RecordShare;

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

        $terms = [];
        $balances = [];
        $breakdowns = [];
        $instalments = [];
        $movements = [];
        $returns = [];
        $breakdownsByObligation = $this->balanceBreakdown->forObligations($record->obligations);

        foreach ($record->obligations as $obligation) {
            if ($obligation->subject_type === SubjectType::Money) {
                foreach ($breakdownsByObligation[(string) $obligation->getKey()] ?? [] as $currency => $breakdown) {
                    $breakdowns[] = [
                        'obligation_title' => $obligation->title,
                        'currency' => (string) $currency,
                        'borrowed_minor' => (int) $breakdown['principal_in'],
                        'charges_minor' => (int) $breakdown['charges_in'],
                        'paid_minor' => (int) $breakdown['settled_total'],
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
                foreach ($this->moneyBalanceQuery->forObligation($obligation) as $currency => $amount) {
                    if ($amount !== 0) {
                        $balances[] = [
                            'obligation_title' => $obligation->title,
                            'currency' => $currency,
                            'amount_minor' => abs($amount),
                            'direction' => $this->directionLabel($obligation->direction->forBalance($amount)),
                        ];
                    }
                }
            } elseif ($obligation->subject_type === SubjectType::Money) {
                foreach ($this->moneyBalanceQuery->forObligation($obligation) as $currency => $amount) {
                    if ($amount !== 0) {
                        $balances[] = [
                            'obligation_title' => $obligation->title,
                            'currency' => $currency,
                            'amount_minor' => abs($amount),
                            'direction' => $this->directionLabel($obligation->direction->forBalance($amount)),
                        ];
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
                'acknowledged_at' => $share->acknowledged_at,
                'acknowledged_name' => $share->acknowledged_name,
            ],
            'record' => [
                'title' => $record->title,
                'obligations' => $record->obligations->map(fn (Obligation $obligation): array => [
                    'direction' => $this->directionLabel($obligation->direction),
                    'status' => __('promises.statuses.'.$obligation->status->value),
                ])->values()->all(),
            ],
            'guarantors' => $record->partyLinks
                ->where('role', PartyRole::Guarantor)
                ->map(static fn ($link): ?string => $link->party?->display_name)
                ->filter()
                ->values()
                ->all(),
            'terms' => $terms,
            'agreement_hash' => $hash,
            'agreement' => $snapshot,
            'acknowledgement_current' => $share->acknowledged_hash === $hash,
            'balances' => $balances,
            'breakdowns' => $breakdowns,
            'instalments' => $instalments,
            'movements' => $movements,
            'returns' => $returns,
            'show_acknowledge_form' => $share->disputed_at === null && $share->acknowledged_at === null,
            'dispute_options' => $share->disputed_at === null ? $record->obligations
                ->filter(static fn (Obligation $obligation): bool => in_array($obligation->status, [ObligationStatus::Open, ObligationStatus::Paused], true))
                ->map(fn (Obligation $obligation): array => [
                    'id' => $obligation->getKey(),
                    'title' => $obligation->title,
                    'direction' => $this->directionLabel($obligation->direction),
                    'subject' => __('promises.subjects.'.$obligation->subject_type->value),
                    'due_on' => $obligation->due_on?->format('d M Y'),
                ])->values()->all() : [],
        ];
    }

    private function directionLabel(Direction $direction): string
    {
        return match ($direction) {
            Direction::Payable => __('share.recorded_payable'),
            Direction::Receivable => __('share.recorded_receivable'),
        };
    }
}

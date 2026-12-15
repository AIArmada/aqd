<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\Instalment;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationShare;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordParty;
use Illuminate\Database\Eloquent\Relations\Relation;

final readonly class AgreementSnapshot
{
    public function __construct(private ChargeTermsHash $chargeTermsHash) {}

    /** @return array<string, mixed> */
    public function forRecord(Record $record): array
    {
        $record->load([
            'profile',
            'partyLinks.party',
            'obligations.moneySubject',
            'obligations.quantitySubject',
            'obligations.commitmentSubject',
            'obligations.recurrence',
            'obligations.chargeTerms',
            'obligations.instalments',
            'obligations.shares.party',
            'obligations.moneyMovements' => function (Relation $query): void {
                $query->where('status', MovementStatus::Confirmed->value);
            },
            'obligations.quantityReturns' => function (Relation $query): void {
                $query->where('status', MovementStatus::Confirmed->value);
            },
        ]);

        return [
            'record_id' => $record->getKey(),
            'title' => $record->title,
            'profile_id' => $record->profile_id,
            'profile_name' => $record->profile->name,
            'parties' => $record->partyLinks->sortBy('id')->map(fn (RecordParty $link): array => [
                'party_id' => $link->party_id,
                'name' => $link->party?->display_name,
                'role' => $link->role->value,
                'is_primary' => $link->is_primary,
            ])->values()->all(),
            'obligations' => $record->obligations->sortBy('id')->map(fn (Obligation $obligation): array => [
                'id' => $obligation->getKey(),
                'title' => $obligation->title,
                'direction' => $obligation->direction->value,
                'status' => $obligation->status->value,
                'closure_reason' => $obligation->closure_reason?->value,
                'subject_type' => $obligation->subject_type->value,
                'kind' => $obligation->kind->value,
                'activated_at' => $obligation->activated_at?->toIso8601String(),
                'activation_note' => $obligation->activation_note,
                'parent_obligation_id' => $obligation->parent_obligation_id,
                'occurrence_sequence' => $obligation->occurrence_sequence,
                'pause_until_on' => $obligation->pause_until_on?->toDateString(),
                'recurrence' => $obligation->recurrence === null ? null : [
                    'frequency' => $obligation->recurrence->frequency->value,
                    'interval_count' => $obligation->recurrence->interval_count,
                    'occurrence_amount_minor' => $obligation->recurrence->occurrence_amount_minor,
                    'currency' => $obligation->recurrence->currency,
                    'start_on' => $obligation->recurrence->start_on->toDateString(),
                    'end_on' => $obligation->recurrence->end_on?->toDateString(),
                    'generated_through_sequence' => $obligation->recurrence->generated_through_sequence,
                ],
                'due_on' => $obligation->due_on?->toDateString(),
                'currency' => $obligation->moneySubject?->currency,
                'quantity' => $obligation->quantitySubject === null ? null : [
                    'name' => $obligation->quantitySubject->name,
                    'total' => $obligation->quantitySubject->total,
                    'unit' => $obligation->quantitySubject->unit,
                    'is_fractionable' => $obligation->quantitySubject->is_fractionable,
                ],
                'done_criteria' => $obligation->commitmentSubject?->done_criteria,
                'principal_movements' => $obligation->moneyMovements->filter(fn (MoneyMovement $movement): bool => in_array($movement->entry, [MoneyEntry::OpeningBalance, MoneyEntry::Advance, MoneyEntry::AdjustmentUp, MoneyEntry::AdjustmentDown, MoneyEntry::Forgiveness, MoneyEntry::WriteOff, MoneyEntry::Offset], true))->sortBy('id')->map(fn (MoneyMovement $movement): array => [
                    'id' => $movement->getKey(),
                    'entry' => $movement->entry->value,
                    'amount_minor' => $movement->amount_minor,
                    'currency' => $movement->currency,
                    'occurred_on' => $movement->occurred_on->toDateString(),
                ])->values()->all(),
                'charge_terms' => $obligation->chargeTerms === null || $obligation->moneySubject === null ? null : $this->chargeTermsHash->canonical($obligation, Money::sumMinor($obligation->moneyMovements->filter(fn (MoneyMovement $movement): bool => $movement->currency === $obligation->moneySubject?->currency && in_array($movement->entry, [MoneyEntry::OpeningBalance, MoneyEntry::Advance], true))->map(static fn (MoneyMovement $movement): int => $movement->amount_minor))),
                'instalments' => $obligation->instalments->sortBy('sequence')->map(fn (Instalment $instalment): array => [
                    'sequence' => $instalment->sequence,
                    'due_on' => $instalment->due_on->toDateString(),
                    'amount_minor' => $instalment->amount_minor,
                    'currency' => $instalment->currency,
                ])->values()->all(),
                'shares' => $obligation->shares->sortBy('party_id')->map(fn (ObligationShare $share): array => [
                    'party_id' => $share->party_id,
                    'name' => $share->party->display_name,
                    'share_bps' => $share->share_bps,
                    'mode' => $share->mode->value,
                    'fixed_minor' => $share->fixed_minor,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** @param array<string, mixed> $snapshot */
    public function obligationDisputeHash(Record $record, string $obligationId, array $snapshot): string
    {
        $obligation = $record->obligations->firstWhere(fn (Obligation $item): bool => (string) $item->getKey() === $obligationId);
        abort_unless($obligation instanceof Obligation, 404);

        $slice = null;
        foreach ($snapshot['obligations'] ?? [] as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $obligationId) {
                $slice = $item;
                break;
            }
        }

        return $this->hash([
            'record_title' => $record->title,
            'archived' => $record->is_archived,
            'profile_timezone' => $record->profile->timezone,
            'obligation' => $slice,
            'status' => $obligation->status->value,
            'completed_at' => $obligation->commitmentSubject?->completed_at?->toIso8601String(),
            'movements' => $obligation->moneyMovements->sortBy('id')->map(fn (MoneyMovement $movement): array => [
                'id' => $movement->getKey(),
                'entry' => $movement->entry->value,
                'amount_minor' => $movement->amount_minor,
                'currency' => $movement->currency,
                'occurred_on' => $movement->occurred_on->toDateString(),
                'signed_effect' => $movement->calculation['signed_effect'] ?? null,
            ])->values()->all(),
            'returns' => $obligation->quantityReturns->sortBy('id')->map(fn (QuantityReturn $return): array => [
                'id' => $return->getKey(),
                'quantity' => $return->quantity,
                'occurred_on' => $return->occurred_on->toDateString(),
            ])->values()->all(),
            'instalments' => $obligation->instalments->sortBy('sequence')->map(fn (Instalment $instalment): array => [
                'sequence' => $instalment->sequence,
                'paid_minor' => $instalment->paid_minor,
            ])->values()->all(),
        ]);
    }

    /** @param array<string, mixed> $snapshot */
    public function hash(array $snapshot): string
    {
        return hash('sha256', json_encode($this->sortKeys($snapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function sortKeys(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortKeys($item);
            }
        }

        return $value;
    }
}

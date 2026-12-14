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
                'subject_type' => $obligation->subject_type->value,
                'due_on' => $obligation->due_on?->toDateString(),
                'currency' => $obligation->moneySubject?->currency,
                'quantity' => $obligation->quantitySubject === null ? null : [
                    'name' => $obligation->quantitySubject->name,
                    'total' => $obligation->quantitySubject->total,
                    'unit' => $obligation->quantitySubject->unit,
                    'is_fractionable' => $obligation->quantitySubject->is_fractionable,
                ],
                'done_criteria' => $obligation->commitmentSubject?->done_criteria,
                'principal_movements' => $obligation->moneyMovements->filter(fn (MoneyMovement $movement): bool => in_array($movement->entry, [MoneyEntry::OpeningBalance, MoneyEntry::Advance, MoneyEntry::AdjustmentUp, MoneyEntry::AdjustmentDown], true))->sortBy('id')->map(fn (MoneyMovement $movement): array => [
                    'id' => $movement->getKey(),
                    'entry' => $movement->entry->value,
                    'amount_minor' => $movement->amount_minor,
                    'currency' => $movement->currency,
                    'occurred_on' => $movement->occurred_on->toDateString(),
                ])->values()->all(),
                'charge_terms' => $obligation->chargeTerms === null || $obligation->moneySubject === null ? null : $this->chargeTermsHash->canonical($obligation, Money::sumMinor($obligation->moneyMovements->filter(fn (MoneyMovement $movement): bool => $movement->currency === $obligation->moneySubject?->currency && in_array($movement->entry, [MoneyEntry::OpeningBalance, MoneyEntry::Advance], true))->map(static fn (MoneyMovement $movement): int => $movement->amount_minor))),
                'instalments' => $obligation->instalments->map(fn (Instalment $instalment): array => [
                    'sequence' => $instalment->sequence,
                    'due_on' => $instalment->due_on->toDateString(),
                    'amount_minor' => $instalment->amount_minor,
                    'currency' => $instalment->currency,
                ])->values()->all(),
                'shares' => $obligation->shares->map(fn (ObligationShare $share): array => [
                    'party_id' => $share->party_id,
                    'name' => $share->party->display_name,
                    'share_bps' => $share->share_bps,
                ])->values()->all(),
            ])->values()->all(),
        ];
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

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use Brick\Math\BigInteger;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

final class BalanceBreakdown
{
    /**
     * @return array<string, array{
     *     principal_in: int,
     *     charges_in: int,
     *     settled_total: int,
     *     unpaid_charges: int,
     *     unpaid_principal: int
     * }>
     */
    public function forObligation(Obligation $obligation): array
    {
        return $this->forObligations(new EloquentCollection([$obligation]))[(string) $obligation->getKey()] ?? [];
    }

    /**
     * @param  Collection<int, Obligation>  $obligations
     * @return array<string, array<string, array{
     *     principal_in: int,
     *     charges_in: int,
     *     settled_total: int,
     *     unpaid_charges: int,
     *     unpaid_principal: int
     * }>>
     */
    public function forObligations(Collection $obligations): array
    {
        if ($obligations->isEmpty()) {
            return [];
        }

        foreach ($obligations->chunk(1000) as $batch) {
            new EloquentCollection($batch->values()->all())->loadMissing('chargeTerms');
        }
        /** @var array<string, EloquentCollection<int, MoneyMovement>> $movementsByObligation */
        $movementsByObligation = [];
        $ids = $obligations->map(static fn (Obligation $obligation): string => (string) $obligation->getKey())->unique()->values()->all();
        foreach (array_chunk($ids, 1000) as $batch) {
            $rows = MoneyMovement::query()
                ->whereIn('obligation_id', $batch)
                ->where('status', MovementStatus::Confirmed->value)
                ->selectRaw('obligation_id, entry, currency, SUM(amount_minor) AS amount_minor')
                ->groupBy('obligation_id', 'entry', 'currency')
                ->get()
                ->groupBy('obligation_id');
            foreach ($rows as $obligationId => $movements) {
                $movementsByObligation[(string) $obligationId] = $movements;
            }
        }
        $breakdowns = [];

        foreach ($obligations as $obligation) {
            $terms = $obligation->chargeTerms;
            $allocationOrder = $terms instanceof ObligationChargeTerm ? $terms->allocation_order : 'charges_first';
            $movementsByCurrency = ($movementsByObligation[(string) $obligation->getKey()] ?? new EloquentCollection)->groupBy('currency');
            $breakdowns[(string) $obligation->getKey()] = [];

            foreach ($movementsByCurrency as $currency => $currencyMovements) {
                $principal = BigInteger::zero();
                $charges = BigInteger::zero();
                $settled = BigInteger::zero();

                foreach ($currencyMovements as $movement) {
                    $amountMinor = BigInteger::of((string) $movement->getRawOriginal('amount_minor'));
                    $entry = $movement->entry;

                    if (in_array($entry, [MoneyEntry::OpeningBalance, MoneyEntry::Advance, MoneyEntry::AdjustmentUp], true)) {
                        $principal = $principal->plus($amountMinor);
                    } elseif ($entry === MoneyEntry::AdjustmentDown) {
                        $principal = $principal->minus($amountMinor);
                    } elseif ($entry->isCharge() || $entry === MoneyEntry::Charge) {
                        $charges = $charges->plus($amountMinor);
                    } elseif ($entry->isSettlement()) {
                        $settled = $settled->plus($amountMinor);
                    }
                }

                $principalIn = $principal->isNegative() ? 0 : Money::checkedMinor((string) $principal);
                $chargesIn = Money::checkedMinor((string) $charges);
                $settledTotal = Money::checkedMinor((string) $settled);

                if ($allocationOrder === 'principal_first') {
                    $unpaidPrincipal = max(0, $principalIn - min($settledTotal, $principalIn));
                    $settledAgainstCharges = max(0, $settledTotal - $principalIn);
                    $unpaidCharges = max(0, $chargesIn - min($settledAgainstCharges, $chargesIn));
                } else {
                    $unpaidCharges = max(0, $chargesIn - min($settledTotal, $chargesIn));
                    $settledAgainstPrincipal = max(0, $settledTotal - $chargesIn);
                    $unpaidPrincipal = max(0, $principalIn - min($settledAgainstPrincipal, $principalIn));
                }

                $breakdowns[(string) $obligation->getKey()][$currency] = [
                    'principal_in' => $principalIn,
                    'charges_in' => $chargesIn,
                    'settled_total' => $settledTotal,
                    'unpaid_charges' => $unpaidCharges,
                    'unpaid_principal' => $unpaidPrincipal,
                ];
            }
        }

        return $breakdowns;
    }

    /**
     * @return array{
     *     principal_in: int,
     *     charges_in: int,
     *     settled_total: int,
     *     unpaid_charges: int,
     *     unpaid_principal: int
     * }
     */
    public function forCurrency(Obligation $obligation, string $currency): array
    {
        return $this->forObligation($obligation)[$currency] ?? [
            'principal_in' => 0,
            'charges_in' => 0,
            'settled_total' => 0,
            'unpaid_charges' => 0,
            'unpaid_principal' => 0,
        ];
    }

    public function outstandingPrincipal(Obligation $obligation, string $currency): int
    {
        return $this->forCurrency($obligation, $currency)['unpaid_principal'];
    }
}

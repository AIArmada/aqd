<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;

final class ChargeTermsHash
{
    public function forObligation(Obligation $obligation): string
    {
        return hash('sha256', json_encode($this->canonical($obligation), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function isAttested(ObligationChargeTerm $terms, string $currentHash): bool
    {
        return $terms->is_formal && is_string($terms->terms_hash) && hash_equals($currentHash, $terms->terms_hash);
    }

    /** @return array<string, mixed> */
    public function canonical(Obligation $obligation, ?int $principalMinor = null): array
    {
        $obligation->loadMissing('moneySubject', 'chargeTerms');
        $terms = $obligation->chargeTerms;

        if (! $terms instanceof ObligationChargeTerm || $obligation->moneySubject === null) {
            throw new \InvalidArgumentException('Charge terms require a money obligation.');
        }

        $principalMinor ??= Money::checkedMinor((string) MoneyMovement::query()
            ->where('obligation_id', $obligation->getKey())
            ->where('currency', $obligation->moneySubject->currency)
            ->where('status', MovementStatus::Confirmed->value)
            ->whereIn('entry', [MoneyEntry::OpeningBalance->value, MoneyEntry::Advance->value])
            ->sum('amount_minor'));

        $canonical = [
            'allocation_order' => $terms->allocation_order,
            'basis' => $terms->basis,
            'cap_minor' => $terms->cap_minor,
            'currency' => $obligation->moneySubject->currency,
            'fixed_total_agreed_upfront' => $terms->fixed_total_agreed_upfront_at !== null,
            'fixed_total_agreed_upfront_by' => $terms->fixed_total_agreed_upfront_by,
            'grace_days' => $terms->grace_days,
            'is_formal' => $terms->is_formal,
            'kind' => $terms->kind,
            'mode' => $terms->mode,
            'penalty_kind' => $terms->penalty_kind,
            'penalty_value' => $terms->penalty_value,
            'period' => $terms->period,
            'principal_minor' => $principalMinor,
            'rate' => $terms->rate,
            'total_payable_minor' => $terms->total_payable_minor,
            'version' => 1,
        ];
        ksort($canonical);

        return $canonical;
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Charges;

use App\Features\PromiseTracker\Models\ObligationChargeTerm;

/**
 * Canonical annual comparison rate for charge terms.
 *
 * Yearly multipliers keep avalanche ordering and projections comparable
 * across daily, monthly and yearly terms. Fixed-total terms accrue no
 * periodic rate, so they normalize to zero.
 */
final readonly class AnnualRate
{
    /** @return numeric-string */
    public static function fromTerms(?ObligationChargeTerm $terms): string
    {
        if ($terms === null || $terms->rate === null || $terms->basis === 'fixed_total' || $terms->kind === 'none') {
            return '0';
        }

        $multiplier = match ($terms->period) {
            'daily' => '365',
            'monthly' => '12',
            default => '1',
        };
        $rate = (string) $terms->rate;
        if (! is_numeric($rate)) {
            return '0';
        }

        return bcmul($rate, $multiplier, 12);
    }
}

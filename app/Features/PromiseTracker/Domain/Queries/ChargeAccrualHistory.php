<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use Carbon\CarbonImmutable;

final class ChargeAccrualHistory
{
    public function confirmedThrough(Obligation $obligation, string $currency): ?CarbonImmutable
    {
        $row = MoneyMovement::query()
            ->where('obligation_id', $obligation->getKey())
            ->where('currency', $currency)
            ->where('status', MovementStatus::Confirmed->value)
            ->whereIn('entry', [MoneyEntry::InterestCharge->value, MoneyEntry::ProfitCharge->value])
            ->whereNotNull('period_key')
            ->whereIn('calculation->basis', ['flat', 'reducing_simple'])
            ->selectRaw("MAX(CASE WHEN calculation->>'window_end' ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN calculation->>'window_end' ELSE occurred_on::text END) AS frontier")
            ->first();

        $date = $row?->getAttribute('frontier');

        return is_string($date) && $date !== '' ? CarbonImmutable::parse($date) : null;
    }
}

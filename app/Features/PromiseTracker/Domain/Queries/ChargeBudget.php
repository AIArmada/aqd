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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class ChargeBudget
{
    public function proposed(Obligation $obligation, string $currency): int
    {
        return Money::checkedMinor((string) $this->charges($obligation, $currency)->where('status', MovementStatus::Proposed->value)->sum('amount_minor'));
    }

    public function remaining(Obligation $obligation, ?ObligationChargeTerm $terms, string $currency, ?string $exceptProposalId = null, ?string $exceptPeriodKey = null): ?int
    {
        if ($terms?->cap_minor === null) {
            return null;
        }

        $confirmed = (string) $this->charges($obligation, $currency)->where('status', MovementStatus::Confirmed->value)->sum('amount_minor');
        $pending = $this->charges($obligation, $currency)->where('status', MovementStatus::Proposed->value);
        if ($exceptProposalId !== null) {
            $pending->whereKeyNot($exceptProposalId);
        }
        if ($exceptPeriodKey !== null) {
            $pending->where(fn (Builder $query): Builder => $query->whereNull('period_key')->orWhere('period_key', '!=', $exceptPeriodKey));
        }

        $used = BigInteger::of($confirmed)->plus((string) $pending->sum('amount_minor'));
        $remaining = BigInteger::of($terms->cap_minor)->minus($used);

        return $remaining->isNegative() ? 0 : $remaining->toInt();
    }

    public function assertAvailable(Obligation $obligation, ?ObligationChargeTerm $terms, string $currency, int $amount, ?string $exceptProposalId = null): void
    {
        $remaining = $this->remaining($obligation, $terms, $currency, $exceptProposalId);
        if ($remaining !== null && $amount > $remaining) {
            throw ValidationException::withMessages(['amount' => __('charges.cap_exceeded')]);
        }
    }

    /** @return Builder<MoneyMovement> */
    private function charges(Obligation $obligation, string $currency): Builder
    {
        return MoneyMovement::query()->where('obligation_id', $obligation->getKey())->where('currency', $currency)
            ->whereIn('entry', [MoneyEntry::Charge->value, MoneyEntry::InterestCharge->value, MoneyEntry::ProfitCharge->value, MoneyEntry::Fee->value, MoneyEntry::Penalty->value]);
    }
}

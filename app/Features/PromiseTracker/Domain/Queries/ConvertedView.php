<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Money\Currency;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use App\Features\PromiseTracker\Models\ExchangeRate;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

final readonly class ConvertedView
{
    public function __construct(private MoneyBalanceQuery $moneyBalanceQuery) {}

    /**
     * @return array{target_currency: string, to_pay: array{amount_minor: int|null, sources: array<string, array{native_amount_minor: int, amount_minor: int|null, rate: string|null, source: string|null, rated_on: string|null, stale: bool|null}>}, to_receive: array{amount_minor: int|null, sources: array<string, array{native_amount_minor: int, amount_minor: int|null, rate: string|null, source: string|null, rated_on: string|null, stale: bool|null}>}}
     */
    public function forProfile(FinancialProfile $profile, string $target, User $viewer): array
    {
        $target = StringNormalizer::uppercase($target);
        if (! Currency::isSupported($target)) {
            throw ValidationException::withMessages(['target' => __('app.fx_target_invalid')]);
        }

        $today = today($profile->timezone);
        $converted = ['target_currency' => $target, 'to_pay' => ['amount_minor' => 0, 'sources' => []], 'to_receive' => ['amount_minor' => 0, 'sources' => []]];
        $rates = [];
        foreach ($this->moneyBalanceQuery->totalsForProfile($profile, $viewer) as $row) {
            $source = StringNormalizer::uppercase((string) $row->currency);
            $bucket = (string) $row->bucket === 'to_pay' ? 'to_pay' : 'to_receive';
            $native = Money::checkedMinor((string) $row->total);
            if (! array_key_exists($source, $rates)) {
                $rates[$source] = $source === $target ? null : $this->rate($profile, $source, $target, $today->toDateString());
            }
            $rate = $rates[$source];
            $sameCurrency = $source === $target;
            $value = $sameCurrency ? '1.00000000' : $rate?->rate;
            $ratedOn = $sameCurrency || $rate === null ? null : $rate->rated_on->toDateString();
            $amount = $value === null ? null : $this->convert($native, $source, $target, $value);

            $converted[$bucket]['sources'][$source] = [
                'native_amount_minor' => $native,
                'amount_minor' => $amount,
                'rate' => $value,
                'source' => $sameCurrency ? null : $rate?->source,
                'rated_on' => $ratedOn,
                'stale' => $sameCurrency || $rate === null ? null : $rate->rated_on->toDateString() < $today->copy()->subDays(30)->toDateString(),
            ];
            $total = $converted[$bucket]['amount_minor'];
            $converted[$bucket]['amount_minor'] = $total === null || $amount === null ? null : Money::addMinor($total, $amount);
        }

        ksort($converted['to_pay']['sources']);
        ksort($converted['to_receive']['sources']);

        return $converted;
    }

    private function rate(FinancialProfile $profile, string $from, string $to, string $today): ?ExchangeRate
    {
        return $profile->exchangeRates()
            ->where('from_currency', $from)
            ->where('to_currency', $to)
            ->where('rated_on', '<=', $today)
            ->latest('rated_on')
            ->first();
    }

    private function convert(int $minor, string $source, string $target, string $rate): int
    {
        return Money::checkedMinor((string) BigDecimal::of($minor)
            ->multipliedBy($rate)
            ->multipliedBy(10 ** Money::precisionFor($target))
            ->dividedBy(10 ** Money::precisionFor($source), 0, RoundingMode::HalfUp));
    }
}

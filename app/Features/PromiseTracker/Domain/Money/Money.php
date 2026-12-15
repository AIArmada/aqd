<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Money;

use AIArmada\CommerceSupport\Support\MoneyFormatter;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use Brick\Math\BigInteger;
use InvalidArgumentException;

final readonly class Money
{
    public int $amountMinor;

    public string $currency;

    public function __construct(int $amountMinor, string $currency)
    {
        $currency = StringNormalizer::uppercaseTrimmed($currency);

        if (! Currency::isSupported($currency)) {
            throw new InvalidArgumentException('Choose a supported currency.');
        }

        if ($amountMinor < 0) {
            throw new InvalidArgumentException('Money values cannot be negative.');
        }

        $this->amountMinor = $amountMinor;
        $this->currency = $currency;
    }

    public static function zero(string $currency): self
    {
        return new self(0, $currency);
    }

    public static function parseMajor(string $amount, string $currency): self
    {
        $currency = StringNormalizer::uppercaseTrimmed($currency);
        $amount = StringNormalizer::trimmed($amount);

        if ($amount === '' || preg_match('/^\d+(?:\.\d+)?$/D', $amount) !== 1) {
            throw new InvalidArgumentException('Enter a valid monetary amount.');
        }

        $precision = self::precisionFor($currency);
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        if (mb_strlen($fraction) > $precision && trim(mb_substr($fraction, $precision), '0') !== '') {
            throw new InvalidArgumentException("{$currency} supports {$precision} decimal places.");
        }

        $minor = ltrim($whole.str_pad(mb_substr($fraction, 0, $precision), $precision, '0'), '0');

        $maximum = (string) PHP_INT_MAX;

        if (strlen($minor) > strlen($maximum) || (strlen($minor) === strlen($maximum) && strcmp($minor, $maximum) > 0)) {
            throw new InvalidArgumentException('Money amount exceeds the supported range.');
        }

        return new self((int) $minor, $currency);
    }

    public function add(self $other): self
    {
        $this->ensureSameCurrency($other);

        if ($other->amountMinor > PHP_INT_MAX - $this->amountMinor) {
            throw new InvalidArgumentException('Money amount exceeds the supported range.');
        }

        return new self($this->amountMinor + $other->amountMinor, $this->currency);
    }

    public static function checkedMinor(int|string $amount): int
    {
        $integer = BigInteger::of($amount);
        if ($integer->abs()->isGreaterThan(PHP_INT_MAX)) {
            throw new MoneyRangeException('Money amount exceeds the supported range.');
        }

        return $integer->toInt();
    }

    public static function addMinor(int $left, int $right): int
    {
        return self::checkedMinor((string) BigInteger::of($left)->plus($right));
    }

    /** @param iterable<int> $amounts */
    public static function sumMinor(iterable $amounts): int
    {
        $total = BigInteger::zero();
        foreach ($amounts as $amount) {
            $total = $total->plus($amount);
        }

        return self::checkedMinor((string) $total);
    }

    public static function display(int $amountMinor, string $currency): string
    {
        $currency = StringNormalizer::uppercase($currency);

        return MoneyFormatter::formatMinorWithScale($amountMinor, self::precisionFor($currency), $currency);
    }

    public static function majorString(int $amountMinor, string $currency): string
    {
        $precision = self::precisionFor($currency);
        $digits = (string) $amountMinor;
        if ($precision === 0) {
            return $digits;
        }
        $digits = str_pad($digits, $precision + 1, '0', STR_PAD_LEFT);

        return substr($digits, 0, -$precision).'.'.substr($digits, -$precision);
    }

    public function format(): string
    {
        return MoneyFormatter::formatMinorWithScale($this->amountMinor, self::precisionFor($this->currency), $this->currency);
    }

    public function formatWithCode(): string
    {
        $major = self::majorString($this->amountMinor, $this->currency);
        [$whole, $fraction] = array_pad(explode('.', $major, 2), 2, null);
        $grouped = number_format((int) $whole, 0, '.', ',');

        return ($fraction === null || $fraction === '' ? $grouped : $grouped.'.'.$fraction).' '.$this->currency;
    }

    public static function precisionFor(string $currency): int
    {
        return Currency::precisionFor($currency);
    }

    private function ensureSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException('Money values must use the same currency.');
        }
    }
}

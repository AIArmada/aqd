<?php

use App\Features\PromiseTracker\Domain\Money\Money;

test('display formats minor units without applying Money value validation', function () {
    expect(Money::display(1250, ' usd '))->toBe('$12.50')
        ->and(Money::display(-1250, 'USD'))->toBe('-$12.50');
});

test('major-unit parsing rejects overflow instead of silently saturating the ledger amount', function () {
    expect(Money::parseMajor('92233720368547758.07', 'MYR')->amountMinor)->toBe(PHP_INT_MAX)
        ->and(Money::parseMajor('0000.00', 'MYR')->amountMinor)->toBe(0)
        ->and(Money::parseMajor('9223372036854775807', 'JPY')->amountMinor)->toBe(PHP_INT_MAX);

    expect(fn () => Money::parseMajor('92233720368547758.08', 'MYR'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::parseMajor('9223372036854775808', 'JPY'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::parseMajor(str_repeat('9', 100), 'MYR'))->toThrow(InvalidArgumentException::class);
});

test('money addition rejects overflow without using floating point', function () {
    expect(new Money(PHP_INT_MAX - 1, 'MYR')->add(new Money(1, 'MYR'))->amountMinor)->toBe(PHP_INT_MAX);

    expect(fn () => new Money(PHP_INT_MAX, 'MYR')->add(new Money(1, 'MYR')))->toThrow(InvalidArgumentException::class);
});

test('aggregate minor unit conversion preserves the symmetric signed range without saturation', function () {
    expect(Money::checkedMinor('9223372036854775807'))->toBe(PHP_INT_MAX)
        ->and(Money::checkedMinor('-9223372036854775807'))->toBe(-PHP_INT_MAX)
        ->and(Money::addMinor(PHP_INT_MAX, -1))->toBe(PHP_INT_MAX - 1);

    expect(fn () => Money::checkedMinor('9223372036854775808'))->toThrow(OverflowException::class)
        ->and(fn () => Money::checkedMinor('-9223372036854775808'))->toThrow(OverflowException::class)
        ->and(fn () => Money::addMinor(PHP_INT_MAX, 1))->toThrow(OverflowException::class);
});

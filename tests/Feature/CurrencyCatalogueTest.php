<?php

use AIArmada\CommerceSupport\Features\ReferenceData\Models\Currency as CatalogueCurrency;
use App\Features\PromiseTracker\Domain\Money\Currency;
use App\Features\PromiseTracker\Domain\Money\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('supported currencies and precision come from the canonical commerce-support catalogue', function (): void {
    $catalogueFile = dirname(new ReflectionClass(CatalogueCurrency::class)->getFileName(), 5).'/resources/data/currencies.php';
    /** @var array<int, array{code: string, precision: int}> $rows */
    $rows = require $catalogueFile;

    $expectedCodes = array_map(static fn (array $row): string => $row['code'], $rows);
    sort($expectedCodes);

    $codes = Currency::codes();
    sort($codes);

    expect($codes)->toBe($expectedCodes)
        ->and(count($codes))->toBeGreaterThan(150)
        ->and(Currency::isSupported('SEK'))->toBeTrue()
        ->and(Currency::isSupported('XXX'))->toBeFalse()
        ->and(Currency::isSupported(null))->toBeFalse();

    foreach ($rows as $row) {
        expect(Money::precisionFor($row['code']))->toBe($row['precision'], $row['code']);
    }

    $seeded = CatalogueCurrency::query()->orderBy('code')->pluck('code')->all();
    expect($seeded)->toBe($expectedCodes);
});

test('money parsing enforces catalogue precision without silent rounding', function (): void {
    expect(Money::parseMajor('1.234', 'BHD')->amountMinor)->toBe(1234)
        ->and(Money::parseMajor('500', 'JPY')->amountMinor)->toBe(500)
        ->and(Money::parseMajor('12.50', 'SEK')->formatWithCode())->toBe('12.50 SEK')
        ->and(Money::parseMajor('1234567.89', 'USD')->formatWithCode())->toBe('1,234,567.89 USD');

    expect(fn (): Money => Money::parseMajor('100.5', 'JPY'))
        ->toThrow(InvalidArgumentException::class, 'JPY supports 0 decimal places.');

    expect(fn (): Money => new Money(100, 'XXX'))
        ->toThrow(InvalidArgumentException::class, 'Choose a supported currency.');
});

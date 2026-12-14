<?php

use App\Features\PromiseTracker\Domain\Money\HouseholdSplit;

test('equal splits distribute the remainder deterministically and sum exactly', function () {
    $allocations = app(HouseholdSplit::class)->equal(10001, ['cara', 'amir', 'bala']);

    expect($allocations)->toBe(['amir' => 3334, 'bala' => 3334, 'cara' => 3333])
        ->and(array_sum($allocations))->toBe(10001);
});

test('fixed splits must sum exactly to the total', function () {
    expect(app(HouseholdSplit::class)->fixed(10000, ['b' => 2500, 'a' => 7500]))->toBe(['a' => 7500, 'b' => 2500])
        ->and(fn () => app(HouseholdSplit::class)->fixed(10000, ['a' => 7500, 'b' => 2499]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(HouseholdSplit::class)->fixed(10000, ['a' => -1, 'b' => 10001]))->toThrow(InvalidArgumentException::class);
});

test('percentage splits allocate by largest remainder and sum exactly', function () {
    $allocations = app(HouseholdSplit::class)->percentage(10001, ['a' => '33.33', 'b' => '33.33', 'c' => '33.34']);

    expect(array_sum($allocations))->toBe(10001)
        ->and($allocations)->toBe(['a' => 3333, 'b' => 3333, 'c' => 3335])
        ->and(fn () => app(HouseholdSplit::class)->percentage(10000, ['a' => '50', 'b' => '49.99']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(HouseholdSplit::class)->percentage(10000, ['a' => '50.001', 'b' => '50']))->toThrow(InvalidArgumentException::class);
});

test('custom splits delegate to largest remainder allocation', function () {
    $allocations = app(HouseholdSplit::class)->custom(10001, [
        ['party_id' => 'a', 'share_bps' => 5000],
        ['party_id' => 'b', 'share_bps' => 5000],
    ]);

    expect(array_sum($allocations))->toBe(10001)
        ->and(max($allocations))->toBe(5001);
});

test('percentage inputs convert to exact stored basis points', function () {
    $split = app(HouseholdSplit::class);

    expect($split->percentToBps('50'))->toBe(5000)
        ->and($split->percentToBps('33.34'))->toBe(3334)
        ->and($split->percentToBps('0.01'))->toBe(1)
        ->and($split->bpsToPercent(3334))->toBe('33.34')
        ->and($split->bpsToPercent(5000))->toBe('50')
        ->and($split->bpsToPercent(1))->toBe('0.01')
        ->and(fn () => $split->percentToBps('100.01'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $split->percentToBps('abc'))->toThrow(InvalidArgumentException::class);
});

test('stored share helpers keep equal and percentage modes exact', function () {
    $split = app(HouseholdSplit::class);

    expect($split->equalShareBps(['b', 'a']))->toBe([
        ['partyId' => 'a', 'shareBps' => 5000],
        ['partyId' => 'b', 'shareBps' => 5000],
    ])
        ->and(fn () => $split->equalShareBps(['a', 'b', 'c']))->toThrow(InvalidArgumentException::class)
        ->and($split->percentageShareBps(['b' => '25.50', 'a' => '74.50']))->toBe([
            ['partyId' => 'a', 'shareBps' => 7450],
            ['partyId' => 'b', 'shareBps' => 2550],
        ])
        ->and(fn () => $split->percentageShareBps(['a' => '50', 'b' => '50.01']))->toThrow(InvalidArgumentException::class);
});

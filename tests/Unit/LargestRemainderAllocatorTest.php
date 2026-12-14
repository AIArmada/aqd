<?php

use App\Features\PromiseTracker\Domain\Money\LargestRemainderAllocator;

test('largest remainder allocation rejects duplicate parties rather than losing minor units', function () {
    expect(fn () => app(LargestRemainderAllocator::class)->allocate(10001, [
        ['party_id' => 'same-party', 'share_bps' => 5000],
        ['party_id' => 'same-party', 'share_bps' => 5000],
    ]))->toThrow(InvalidArgumentException::class);
});

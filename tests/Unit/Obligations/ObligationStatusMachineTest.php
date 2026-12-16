<?php

use App\Features\Aqd\Domain\Obligations\ObligationStatusMachine;

test('empty balances are not settled', function () {
    expect((new ObligationStatusMachine)->isSettled([]))->toBeFalse();
});

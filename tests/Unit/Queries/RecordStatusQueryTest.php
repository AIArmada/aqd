<?php

use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Queries\RecordStatusQuery;

test('record statuses derived from loaded obligations preserve precedence', function () {
    $query = new RecordStatusQuery;

    expect($query->fromStatuses([]))->toBe(ObligationStatus::Open)
        ->and($query->fromStatuses([ObligationStatus::Settled, 'settled']))->toBe(ObligationStatus::Settled)
        ->and($query->fromStatuses([ObligationStatus::Settled, 'paused']))->toBe(ObligationStatus::Paused)
        ->and($query->fromStatuses([ObligationStatus::Paused, 'disputed']))->toBe(ObligationStatus::Disputed)
        ->and($query->fromStatuses([ObligationStatus::Settled, 'open']))->toBe(ObligationStatus::Open);
});

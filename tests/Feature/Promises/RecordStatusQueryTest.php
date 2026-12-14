<?php

use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Queries\RecordStatusQuery;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

test('record status query accepts enum-casted persisted obligation statuses', function () {
    $record = Record::factory()->create();
    Obligation::factory()->for($record)->create(['status' => ObligationStatus::Settled]);

    expect((new RecordStatusQuery)->forRecord($record))->toBe(ObligationStatus::Settled);
});

<?php

use App\Features\Aqd\Domain\Enums\ObligationStatus;
use App\Features\Aqd\Domain\Queries\RecordStatusQuery;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\Record;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

test('record status query accepts enum-casted persisted obligation statuses', function () {
    $record = Record::factory()->create();
    Obligation::factory()->for($record)->create(['status' => ObligationStatus::Settled]);

    expect((new RecordStatusQuery)->forRecord($record))->toBe(ObligationStatus::Settled);
});

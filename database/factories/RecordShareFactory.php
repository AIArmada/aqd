<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<RecordShare> */
class RecordShareFactory extends Factory
{
    #[\Override]
    protected $model = RecordShare::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'record_id' => Record::factory(),
            'token_hash' => hash('sha256', Str::random(64)),
            'created_by' => User::factory(),
            'expires_at' => now()->addDays(7),
            'revoked_at' => null,
            'acknowledged_at' => null,
            'acknowledged_name' => null,
            'disputed_at' => null,
            'disputed_obligation_id' => null,
            'disputed_name' => null,
            'dispute_note' => null,
        ];
    }
}

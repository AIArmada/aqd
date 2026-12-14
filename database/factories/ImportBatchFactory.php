<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ImportBatch> */
class ImportBatchFactory extends Factory
{
    #[\Override]
    protected $model = ImportBatch::class;

    public function definition(): array
    {
        return ['profile_id' => FinancialProfile::factory(), 'created_by' => fn (array $attributes): string => (string) FinancialProfile::query()->whereKey($attributes['profile_id'])->firstOrFail()->owner_user_id, 'source_hash' => fake()->sha256(), 'filename' => 'statement.csv', 'row_count' => 0];
    }
}

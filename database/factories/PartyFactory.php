<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\Aqd\Domain\Enums\PartyKind;
use App\Features\Aqd\Domain\Enums\PartyStatus;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\Party;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Party> */
class PartyFactory extends Factory
{
    #[\Override]
    protected $model = Party::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'profile_id' => FinancialProfile::factory(),
            'kind' => PartyKind::Individual,
            'display_name' => fake()->name(),
            'status' => PartyStatus::Active,
        ];
    }
}

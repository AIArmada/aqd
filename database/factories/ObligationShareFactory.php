<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\Aqd\Domain\Enums\ShareMode;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\ObligationShare;
use App\Features\Aqd\Models\Party;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ObligationShare>
 */
class ObligationShareFactory extends Factory
{
    #[\Override]
    protected $model = ObligationShare::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'obligation_id' => Obligation::factory(),
            'party_id' => Party::factory(),
            'share_bps' => 10000,
            'mode' => ShareMode::Percentage,
            'baseline_minor' => 0,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (ObligationShare $share): void {
            if ($share->mode === ShareMode::Fixed) {
                $share->baseline_minor = (int) $share->fixed_minor;
            }
        });
    }
}

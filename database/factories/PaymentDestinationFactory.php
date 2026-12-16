<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\Aqd\Domain\Enums\PaymentDestinationKind;
use App\Features\Aqd\Models\Party;
use App\Features\Aqd\Models\PaymentDestination;
use App\Features\Aqd\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PaymentDestination> */
class PaymentDestinationFactory extends Factory
{
    #[\Override]
    protected $model = PaymentDestination::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'party_id' => Party::factory(),
            'kind' => PaymentDestinationKind::BankAccount,
            'label' => 'Main account',
            'details_encrypted' => '1234567894567',
            'attested_by' => null,
            'attested_at' => null,
            'created_by' => User::factory(),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TrustedContact> */
class TrustedContactFactory extends Factory
{
    #[\Override]
    protected $model = TrustedContact::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'financial_profile_id' => FinancialProfile::factory(),
            'nominated_by' => User::factory(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'status' => TrustedContactStatus::Nominated,
            'verification_code_hash' => null,
            'verification_expires_at' => null,
            'verification_attempts' => 0,
            'verified_at' => null,
            'last_reviewed_at' => null,
            'review_due_at' => null,
        ];
    }
}

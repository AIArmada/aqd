<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Domain\Enums\LegacyAccessStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\LegacyAccessRequest;
use App\Features\PromiseTracker\Models\TrustedContact;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LegacyAccessRequest> */
class LegacyAccessRequestFactory extends Factory
{
    #[\Override]
    protected $model = LegacyAccessRequest::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'financial_profile_id' => FinancialProfile::factory(),
            'trusted_contact_id' => TrustedContact::factory(),
            'status' => LegacyAccessStatus::Requested,
            'reason' => fake()->sentence(),
            'proof_reference' => 'proof-'.fake()->word(),
            'verification_code_hash' => null,
            'verification_expires_at' => null,
            'verification_attempts' => 0,
            'access_expires_at' => null,
            'decided_by' => null,
            'decision_note' => null,
            'decided_at' => null,
        ];
    }
}

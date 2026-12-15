<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Domain\Enums\ShareVerificationLevel;
use App\Features\PromiseTracker\Models\ProposalConsent;
use App\Features\PromiseTracker\Models\RecordProposal;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProposalConsent> */
class ProposalConsentFactory extends Factory
{
    #[\Override]
    protected $model = ProposalConsent::class;

    public function definition(): array
    {
        return [
            'proposal_id' => RecordProposal::factory(),
            'party_id' => null,
            'name' => fake()->name(),
            'level' => ShareVerificationLevel::Claimed,
            'channel_note' => 'Confirmed by phone.',
            'consented_at' => now(),
            'recorded_by_user_id' => null,
            'origin_share_id' => null,
        ];
    }
}

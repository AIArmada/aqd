<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ProposalOrigin;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\App;

/** @extends Factory<RecordProposal> */
class RecordProposalFactory extends Factory
{
    #[\Override]
    protected $model = RecordProposal::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $terms = ['due_on' => now()->addDays(30)->toDateString()];

        return [
            'record_id' => Record::factory(),
            'obligation_id' => Obligation::factory(),
            'origin' => ProposalOrigin::Profile,
            'originator_user_id' => User::factory(),
            'originator_share_id' => null,
            'originator_name' => fake()->name(),
            'recipient_party_id' => null,
            'kind' => ProposalKind::DueDateExtension,
            'status' => ProposalStatus::Sent,
            'terms' => $terms,
            'terms_hash' => App::make(AgreementSnapshot::class)->hash(['kind' => ProposalKind::DueDateExtension->value, 'terms' => $terms]),
            'rationale' => null,
            'version' => 1,
            'supersedes_id' => null,
            'expires_at' => now()->addDays(14),
            'responded_name' => null,
            'responded_at' => null,
            'applied_at' => null,
        ];
    }
}

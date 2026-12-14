<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyPrivateNote;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PartyPrivateNote> */
class PartyPrivateNoteFactory extends Factory
{
    #[\Override]
    protected $model = PartyPrivateNote::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'party_id' => Party::factory(),
            'user_id' => User::factory(),
            'party_label' => 'Person',
            'note' => 'Personal note',
        ];
    }
}

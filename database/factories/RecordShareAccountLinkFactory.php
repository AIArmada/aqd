<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\RecordShareAccountLink;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecordShareAccountLink>
 */
final class RecordShareAccountLinkFactory extends Factory
{
    #[\Override]
    protected $model = RecordShareAccountLink::class;

    public function configure(): static
    {
        return $this->afterMaking(function (RecordShareAccountLink $link): void {
            if ($link->share instanceof RecordShare) {
                $link->record_id ??= $link->share->record_id;
                if ($link->share->recipient_party_id !== null) {
                    $link->recipient_party_id ??= $link->share->recipient_party_id;
                }
            }
        });
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'record_share_id' => RecordShare::factory(),
            'record_id' => null,
            'user_id' => User::factory(),
            'recipient_party_id' => null,
            'email_snapshot' => 'recipient@example.test',
            'consented_at' => now(),
            'revoked_at' => null,
        ];
    }
}

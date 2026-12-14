<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Commands;

use App\Features\PromiseTracker\Actions\Profiles\SetProfileEntitlement as SetProfileEntitlementAction;
use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use App\Features\PromiseTracker\Models\FinancialProfile;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class SetProfileEntitlement extends Command
{
    #[\Override]
    protected $signature = 'promise:set-entitlement {profile} {tier} {--status=active} {--until=} {--reference=}';

    #[\Override]
    protected $description = 'Set a workspace entitlement tier/status (operator path until a billing provider is connected)';

    public function handle(SetProfileEntitlementAction $setEntitlement): int
    {
        $tier = EntitlementTier::tryFrom((string) $this->argument('tier'));
        $status = EntitlementStatus::tryFrom((string) $this->option('status'));
        if ($tier === null || $status === null) {
            throw new InvalidArgumentException('Tier must be one of: '.implode(', ', array_column(EntitlementTier::cases(), 'value')).'; status one of: '.implode(', ', array_column(EntitlementStatus::cases(), 'value')).'.');
        }

        $profile = FinancialProfile::query()->whereKey((string) $this->argument('profile'))->firstOrFail();
        $until = $this->option('until');
        $endsAt = is_string($until) && $until !== '' ? Carbon::parse($until) : null;
        $reference = $this->option('reference');

        $setEntitlement->handle($profile, $tier, $status, $endsAt, is_string($reference) && $reference !== '' ? $reference : null);

        $this->info("Entitlement for {$profile->getKey()} set to {$tier->value}/{$status->value}.");

        return self::SUCCESS;
    }
}

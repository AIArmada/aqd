<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Commands;

use App\Features\PromiseTracker\Actions\Money\GenerateCharges;
use App\Features\PromiseTracker\Models\FinancialProfile;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class GenerateDueCharges extends Command
{
    #[\Override]
    protected $signature = 'charges:generate-due';

    #[\Override]
    protected $description = 'Generate due charge proposals and eligible automatic charges';

    public function handle(GenerateCharges $generateCharges): int
    {
        $generated = 0;
        $skipped = 0;
        $timezones = FinancialProfile::query()->where('is_archived', false)->distinct()->orderBy('timezone')->pluck('timezone');

        foreach ($timezones as $timezone) {
            $today = CarbonImmutable::now((string) $timezone);
            $profiles = FinancialProfile::query()
                ->where('is_archived', false)
                ->where('timezone', $timezone)
                ->orderBy('id')
                ->get();

            foreach ($profiles as $profile) {
                $result = $generateCharges->forProfile($profile, $today);
                $generated += $result['generated'];
                $skipped += $result['skipped'];
            }
        }

        $this->info("Generated {$generated} charge movement(s); skipped {$skipped} guarded configuration(s).");

        return self::SUCCESS;
    }
}

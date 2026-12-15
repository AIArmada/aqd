<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Commands;

use App\Features\PromiseTracker\Actions\Obligations\MaterializeDueOccurrences;
use Illuminate\Console\Command;

final class GenerateDueOccurrences extends Command
{
    #[\Override]
    protected $signature = 'occurrences:generate-due';

    #[\Override]
    protected $description = 'Materialize recurrence occurrences due today in each profile timezone';

    public function handle(MaterializeDueOccurrences $materializeDueOccurrences): int
    {
        $result = $materializeDueOccurrences->handle();

        $this->info("Generated {$result['generated']} recurrence occurrence(s) across {$result['parents']} schedule(s); skipped {$result['skipped']} failed schedule(s).");

        return $result['skipped'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}

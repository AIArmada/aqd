<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Commands;

use App\Features\PromiseTracker\Actions\Obligations\ResumeDuePauses as ResumeDuePausesAction;
use Illuminate\Console\Command;

final class ResumeDuePauses extends Command
{
    #[\Override]
    protected $signature = 'promises:resume-due-pauses';

    #[\Override]
    protected $description = 'Resume paused promises whose pause end date has been reached';

    public function handle(ResumeDuePausesAction $resumeDuePauses): int
    {
        $count = $resumeDuePauses->handle();

        $this->info("Resumed {$count} paused promise(s).");

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Features\Aqd\Commands;

use App\Features\Aqd\Actions\Obligations\ResumeDuePauses as ResumeDuePausesAction;
use Illuminate\Console\Command;

final class ResumeDuePauses extends Command
{
    #[\Override]
    protected $signature = 'obligations:resume-due-pauses';

    #[\Override]
    protected $description = 'Resume paused records whose pause end date has been reached';

    public function handle(ResumeDuePausesAction $resumeDuePauses): int
    {
        $count = $resumeDuePauses->handle();

        $this->info("Resumed {$count} paused record(s).");

        return self::SUCCESS;
    }
}

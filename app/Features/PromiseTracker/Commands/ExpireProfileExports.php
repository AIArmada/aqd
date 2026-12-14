<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Commands;

use App\Features\PromiseTracker\Actions\Exports\ExpireProfileExports as ExpireProfileExportsAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('exports:expire')]
#[Description('Remove expired private export artifacts')]
class ExpireProfileExports extends Command
{
    public function handle(ExpireProfileExportsAction $expire): int
    {
        return $expire->handle() === 0 ? self::SUCCESS : self::FAILURE;
    }
}

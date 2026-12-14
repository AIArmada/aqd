<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Exports;

use App\Features\PromiseTracker\Persistence\ProfileExportStorage;

final readonly class ExpireProfileExports
{
    public function __construct(private ProfileExportStorage $storage) {}

    public function handle(): int
    {
        return $this->storage->expire();
    }
}

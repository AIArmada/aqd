<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Evidence;

use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class ScheduleEvidenceDisposal
{
    public function handle(string $path): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Evidence disposal must be scheduled within a database transaction.');
        }

        DB::table('evidence_disposals')->insertOrIgnore(['disk_path' => $path]);
    }
}

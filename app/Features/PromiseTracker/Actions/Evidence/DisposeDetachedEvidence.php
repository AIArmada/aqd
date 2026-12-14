<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Evidence;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use RuntimeException;
use Throwable;

final readonly class DisposeDetachedEvidence
{
    public function handle(): int
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Evidence disposal must run outside a database transaction.');
        }

        $failures = 0;

        foreach (DB::table('evidence_disposals')->lazyById(100, 'disk_path') as $disposal) {
            $path = $disposal->disk_path;
            if (! is_string($path)) {
                throw new RuntimeException('Invalid evidence disposal path.');
            }

            try {
                if (! Storage::disk('private')->delete($path)) {
                    throw new RuntimeException('Unable to dispose of detached evidence.');
                }
            } catch (Throwable $exception) {
                report($exception);
                $failures++;

                continue;
            }

            DB::table('evidence_disposals')->where('disk_path', $path)->delete();
        }

        return $failures;
    }
}

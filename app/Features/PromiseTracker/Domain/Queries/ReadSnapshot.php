<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use Closure;
use Illuminate\Support\Facades\DB;

final class ReadSnapshot
{
    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function run(Closure $read): mixed
    {
        if (DB::transactionLevel() > 0) {
            return $read();
        }

        return DB::transaction(static function () use ($read): mixed {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $read();
        });
    }
}

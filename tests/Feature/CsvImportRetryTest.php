<?php

namespace Tests\Feature;

use App\Features\PromiseTracker\Actions\Data\ImportCsvData;
use App\Features\PromiseTracker\Actions\Imports\ImportCsv;
use App\Features\PromiseTracker\Models\ImportBatch;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CsvImportRetryTest extends TestCase
{
    use DatabaseMigrations;

    public function test_a_serialization_failure_retries_the_complete_csv_without_losing_rows(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $file = UploadedFile::fake()->createWithContent('retry.csv', implode("\n", [
            'occurred_on,currency,description,amount_minor',
            '2026-10-17,MYR,First row,1000',
            '2026-10-18,MYR,Second row,2000',
        ]));
        $attempts = 0;
        ImportBatch::updated(static function () use (&$attempts): void {
            $attempts++;
            if ($attempts === 1) {
                DB::statement("DO \$\$ BEGIN RAISE EXCEPTION 'serialization failure' USING ERRCODE = '40001'; END \$\$");
            }
        });

        self::assertSame(0, DB::transactionLevel());
        $batch = app(ImportCsv::class)->handle($user, $profile, ImportCsvData::fromInput(['file' => $file]));

        self::assertSame(2, $attempts);
        self::assertSame(2, $batch->row_count);
        self::assertSame([1000, 2000], $batch->rows()->orderBy('amount_minor')->pluck('amount_minor')->all());
        $this->assertDatabaseCount('import_batches', 1);
        $this->assertDatabaseCount('import_rows', 2);
    }
}

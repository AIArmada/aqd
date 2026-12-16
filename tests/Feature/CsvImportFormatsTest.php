<?php

namespace Tests\Feature;

use App\Features\Aqd\Actions\Data\CreateRecordData;
use App\Features\Aqd\Actions\Data\ImportCsvData;
use App\Features\Aqd\Actions\Imports\ImportCsv;
use App\Features\Aqd\Actions\Records\CreateRecord;
use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CsvImportFormatsTest extends TestCase
{
    use RefreshDatabase;

    public function test_major_amounts_and_supported_date_formats_are_imported(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $majorFile = UploadedFile::fake()->createWithContent('major.csv', implode("\n", [
            'occurred_on,currency,description,amount',
            '17/10/2026,MYR,October purchase,12.34',
            '17 Oct 2026,MYR,Small purchase,0.01',
        ]));

        $majorBatch = app(ImportCsv::class)->handle($user, $profile, ImportCsvData::fromInput(['file' => $majorFile]));
        $rows = $majorBatch->rows()->get();
        $amounts = $rows->pluck('amount_minor', 'description');
        self::assertSame(1234, $amounts->get('October purchase'));
        self::assertSame(1, $amounts->get('Small purchase'));
        self::assertSame(['2026-10-17', '2026-10-17'], $rows->map(static fn ($row): string => $row->occurred_on->toDateString())->all());

        $minorFile = UploadedFile::fake()->createWithContent('minor.csv', implode("\n", [
            'occurred_on,currency,description,amount_minor',
            '2026-10-18,MYR,Existing export row,2500',
        ]));
        $minorBatch = app(ImportCsv::class)->handle($user, $profile, ImportCsvData::fromInput(['file' => $minorFile]));
        self::assertSame(2500, $minorBatch->rows()->firstOrFail()->amount_minor);
    }

    public function test_csv_with_both_amount_headers_is_rejected_as_ambiguous(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $file = UploadedFile::fake()->createWithContent('ambiguous.csv', implode("\n", [
            'occurred_on,currency,description,amount_minor,amount',
            '2026-10-17,MYR,Ambiguous row,100,1.00',
        ]));

        try {
            app(ImportCsv::class)->handle($user, $profile, ImportCsvData::fromInput(['file' => $file]));
            self::fail('A file with both amount columns must be rejected.');
        } catch (ValidationException $exception) {
            self::assertSame(__('records.csv_header_invalid'), $exception->errors()['file'][0]);
        }
    }

    public function test_invalid_csv_dates_return_a_row_validation_error_without_importing_rows(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $file = UploadedFile::fake()->createWithContent('invalid-date.csv', implode("\n", [
            'occurred_on,currency,description,amount',
            '31/02/2026,MYR,Impossible date,1.00',
        ]));

        try {
            app(ImportCsv::class)->handle($user, $profile, ImportCsvData::fromInput(['file' => $file]));
            self::fail('Invalid dates must be returned as a row validation error.');
        } catch (ValidationException $exception) {
            self::assertSame(__('records.csv_row_date_invalid', ['row' => 2]), $exception->errors()['file'][0]);
        }

        $this->assertDatabaseCount('import_batches', 0);
    }

    public function test_matching_loads_candidate_balances_once_for_multiple_rows(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $other = User::factory()->create();
        $matching = app(CreateRecord::class)->handle($user, $profile, CreateRecordData::fromInput([
            'partyName' => 'Matching invoice',
            'purpose' => 'Matching invoice',
            'direction' => Direction::Payable->value,
            'amount' => '100.00',
        ], 'MYR'))->obligations->firstOrFail();
        app(CreateRecord::class)->handle($other, $other->financialProfiles()->firstOrFail(), CreateRecordData::fromInput([
            'partyName' => 'Other profile invoice',
            'purpose' => 'Other profile invoice',
            'direction' => Direction::Payable->value,
            'amount' => '1000.00',
        ], 'MYR'));
        $file = UploadedFile::fake()->createWithContent('batch.csv', implode("\n", [
            'occurred_on,currency,description,amount_minor',
            '2026-10-17,MYR,Matching invoice,1000',
            '2026-10-18,MYR,Matching invoice,2000',
            '2026-10-19,MYR,Other profile invoice,20000',
        ]));

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $batch = app(ImportCsv::class)->handle($user, $profile, ImportCsvData::fromInput(['file' => $file]));
            $queries = collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_contains($query['query'], 'SUM(CASE') && str_contains($query['query'], 'money_movements'));
            self::assertCount(1, $queries);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $rows = $batch->rows->keyBy('amount_minor');
        self::assertSame($matching->getKey(), $rows->get(1000)->suggested_obligation_id);
        self::assertSame($matching->getKey(), $rows->get(2000)->suggested_obligation_id);
        self::assertNull($rows->get(20000)->suggested_obligation_id);
    }
}

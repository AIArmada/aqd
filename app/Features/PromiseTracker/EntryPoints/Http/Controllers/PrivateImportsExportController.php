<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Exports\ReadSnapshot;
use App\Features\PromiseTracker\Domain\Queries\CsvRowWriter;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PrivateImportsExportController
{
    public function __invoke(ReadSnapshot $snapshot): StreamedResponse
    {
        $user = request()->user();
        abort_unless($user instanceof User, 401);

        return response()->streamDownload(function () use ($snapshot, $user): void {
            $snapshot->run(function () use ($user): void {
                $output = fopen('php://output', 'wb');
                if ($output === false) {
                    throw new RuntimeException('Unable to write private statement export.');
                }

                try {
                    CsvRowWriter::write($output, ['filename', 'occurred_on', 'amount_minor', 'currency', 'description', 'status']);
                    foreach (ImportRow::query()->whereHas('batch', fn (Builder $batches): Builder => $batches->where('created_by', $user->getKey()))
                        ->with('batch')->lazyById(500) as $row) {
                        CsvRowWriter::write($output, [
                            $row->batch->filename,
                            $row->occurred_on?->toDateString(),
                            $row->amount_minor,
                            $row->currency,
                            $row->description,
                            $row->status->value,
                        ]);
                    }
                } finally {
                    fclose($output);
                }
            });
        }, 'ipromise-private-statements.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}

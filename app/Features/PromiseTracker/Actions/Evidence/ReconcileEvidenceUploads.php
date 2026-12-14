<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Evidence;

use App\Features\PromiseTracker\Domain\Attachments\EvidenceUploadIntent;
use App\Features\PromiseTracker\Models\Attachment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use RuntimeException;
use Throwable;

final readonly class ReconcileEvidenceUploads
{
    public function handle(): int
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Evidence upload reconciliation requires an independent transaction.');
        }

        $failures = 0;
        foreach (Storage::disk('private')->files(EvidenceUploadIntent::DIRECTORY) as $marker) {
            try {
                DB::transaction(function () use ($marker): void {
                    if (! EvidenceUploadIntent::markerIsValid($marker)) {
                        throw new RuntimeException('Invalid evidence upload intent marker.');
                    }

                    $lock = DB::selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS acquired', [$marker]);
                    if (! ($lock->acquired ?? false)) {
                        return;
                    }

                    $disk = Storage::disk('private');
                    if (! $disk->exists($marker)) {
                        return;
                    }

                    $path = $disk->get($marker);
                    if (! is_string($path) || ! EvidenceUploadIntent::pathIsValid($path)) {
                        throw new RuntimeException('Invalid evidence upload intent path.');
                    }

                    if (! Attachment::withTrashed()->where('disk_path', $path)->exists() && ! $disk->delete($path)) {
                        throw new RuntimeException('Unable to dispose of unreferenced evidence.');
                    }

                    if (! $disk->delete($marker)) {
                        throw new RuntimeException('Unable to clear evidence upload intent.');
                    }
                });
            } catch (Throwable $exception) {
                report($exception);
                $failures++;
            }
        }

        return $failures;
    }
}

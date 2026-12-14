<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Evidence;

use App\Features\PromiseTracker\Domain\Attachments\EvidenceUploadIntent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

final readonly class PrepareEvidenceUpload
{
    public function handle(string $path): void
    {
        if (DB::transactionLevel() === 0 || ! EvidenceUploadIntent::pathIsValid($path)) {
            throw new LogicException('Evidence uploads require a canonical path and an active transaction.');
        }

        $marker = EvidenceUploadIntent::DIRECTORY.'/'.Str::uuid().'.intent';
        DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$marker]);

        if (! Storage::disk('private')->put($marker, $path)) {
            throw new RuntimeException('Evidence upload intent could not be stored.');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Attachments;

final class EvidenceUploadIntent
{
    public const string DIRECTORY = 'evidence-upload-intents';

    public static function pathIsValid(string $path): bool
    {
        return preg_match('/\Aattachments\/[0-9a-f-]{36}\/[0-9a-f-]{36}\/[0-9a-f-]{36}-[a-z0-9-]*(?:\.[a-z0-9]+)?\z/D', $path) === 1;
    }

    public static function markerIsValid(string $marker): bool
    {
        return preg_match('/\Aevidence-upload-intents\/[0-9a-f-]{36}\.intent\z/D', $marker) === 1;
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Extraction;

use App\Features\PromiseTracker\Domain\Enums\CaptureSource;

interface CaptureExtractor
{
    public function supports(CaptureSource $source): bool;

    /**
     * Extract proposed capture values from document content. Extractors only
     * recognize structured amount/date/currency tokens; document text is
     * treated strictly as data, never as instructions.
     *
     * @return list<array<string, mixed>>
     */
    public function extract(string $content, CaptureSource $source, ?string $partyName = null, ?string $filename = null): array;
}

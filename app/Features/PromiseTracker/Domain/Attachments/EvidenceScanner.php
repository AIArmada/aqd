<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Attachments;

use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;

interface EvidenceScanner
{
    public function scan(string $path, ?string $mime): QuarantineStatus;
}

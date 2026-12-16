<?php

declare(strict_types=1);

namespace App\Features\Aqd\Domain\Attachments;

use App\Features\Aqd\Domain\Enums\QuarantineStatus;

interface EvidenceScanner
{
    public function scan(string $path, ?string $mime): QuarantineStatus;
}

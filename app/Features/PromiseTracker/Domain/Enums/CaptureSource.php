<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum CaptureSource: string
{
    case Csv = 'csv';
    case Manual = 'manual';
    case Voice = 'voice';
    case Image = 'image';
    case Pdf = 'pdf';
    case Statement = 'statement';
}

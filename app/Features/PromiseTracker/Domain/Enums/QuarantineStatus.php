<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum QuarantineStatus: string
{
    case Pending = 'pending';
    case SignatureChecked = 'signature_checked';
    case ScanClean = 'scan_clean';
    case ScanRejected = 'scan_rejected';
    case ScanUnavailable = 'scan_unavailable';

    public function isDownloadableFor(?string $mime, bool $isLink): bool
    {
        if ($isLink) {
            return $this === self::SignatureChecked || $this === self::ScanClean;
        }

        return match ($this) {
            self::ScanClean => true,
            self::SignatureChecked => $mime !== null && str_starts_with(strtolower($mime), 'text/'),
            default => false,
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Attachments\EvidenceScanner;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;

final readonly class FileSignatureEvidenceScanner implements EvidenceScanner
{
    public function scan(string $path, ?string $mime): QuarantineStatus
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return QuarantineStatus::ScanRejected;
        }
        try {
            $head = fread($handle, 8192);
        } finally {
            fclose($handle);
        }
        if ($head === false || $head === '') {
            return QuarantineStatus::ScanRejected;
        }

        $detected = $this->detect($head);

        return match (true) {
            $detected === null => QuarantineStatus::Pending,
            $mime !== null && $mime !== '' && ! $this->mimeMatches($detected, $mime) => QuarantineStatus::ScanRejected,
            default => QuarantineStatus::SignatureChecked,
        };
    }

    private function detect(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, '%PDF-') => 'pdf',
            str_starts_with($head, "\x89PNG\r\n\x1a\n") => 'png',
            str_starts_with($head, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($head, 'RIFF') && str_contains(substr($head, 0, 16), 'WEBP') => 'webp',
            str_starts_with($head, "PK\x03\x04") => 'zip',
            str_starts_with($head, "\xD0\xCF\x11\xE0") => 'ole',
            ! str_contains($head, "\0") && mb_check_encoding($head, 'UTF-8') => 'text',
            default => null,
        };
    }

    private function mimeMatches(string $detected, string $mime): bool
    {
        $mime = strtolower(trim($mime));

        return match ($detected) {
            'pdf' => $mime === 'application/pdf',
            'png' => $mime === 'image/png',
            'jpeg' => $mime === 'image/jpeg',
            'webp' => $mime === 'image/webp',
            'zip' => str_contains($mime, 'zip') || str_contains($mime, 'document') || str_contains($mime, 'spreadsheet') || str_contains($mime, 'presentation'),
            'ole' => str_contains($mime, 'msword') || str_contains($mime, 'ms-excel') || str_contains($mime, 'ole'),
            'text' => str_starts_with($mime, 'text/'),
            default => false,
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Attachments\EvidenceScanner;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;

final readonly class PolicyEvidenceScanner implements EvidenceScanner
{
    public function __construct(
        private FileSignatureEvidenceScanner $signature,
        private EvidenceScanner $malwareScanner,
    ) {}

    public function scan(string $path, ?string $mime): QuarantineStatus
    {
        $signatureResult = $this->signature->scan($path, $mime);
        if ($signatureResult === QuarantineStatus::ScanRejected) {
            return QuarantineStatus::ScanRejected;
        }
        if (! $this->avEnabled()) {
            return $signatureResult;
        }

        $avResult = $this->malwareScanner->scan($path, $mime);

        return match ($avResult) {
            QuarantineStatus::ScanClean, QuarantineStatus::ScanRejected => $avResult,
            default => QuarantineStatus::ScanUnavailable,
        };
    }

    private function avEnabled(): bool
    {
        return (bool) config('ipromise.av.enabled', false);
    }
}

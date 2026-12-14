<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use OverflowException;

final class ProfileArchiveLimits
{
    public const int MAX_ARCHIVE_KIB = 102400;

    public const int MAX_EXPANDED_BYTES = self::MAX_ARCHIVE_KIB * 1024;

    public const int MAX_MANIFEST_BYTES = 16777216;

    public const int MAX_ENTRIES = 10000;

    private int $remaining = self::MAX_EXPANDED_BYTES;

    private int $entries = 0;

    public function add(string $name, int $bytes): bool
    {
        if ($bytes < 0 || $bytes > $this->remaining || $this->entries >= self::MAX_ENTRIES
            || ($name === 'export.json' && $bytes > self::MAX_MANIFEST_BYTES)) {
            return false;
        }

        $this->remaining -= $bytes;
        $this->entries++;

        return true;
    }

    public function remainingBytes(): int
    {
        return $this->remaining;
    }

    public static function assertManifestBytes(int $bytes): void
    {
        if ($bytes > self::MAX_MANIFEST_BYTES) {
            throw new OverflowException('Profile archive manifest exceeds its size limit.');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Continuity;

use App\Features\PromiseTracker\Persistence\HandoverPackageCrypto;
use InvalidArgumentException;
use RuntimeException;

final readonly class DecryptHandoverPackage
{
    public function __construct(private readonly HandoverPackageCrypto $crypto) {}

    /** @return array<string, mixed> */
    public function handle(string $package, string $passphrase): array
    {
        if (strlen($package) > 25_000_000) {
            throw new InvalidArgumentException('This handover package is too large.');
        }
        try {
            $payload = $this->crypto->decrypt($package, $passphrase);
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException($exception->getMessage(), previous: $exception);
        }
        if (($payload['format'] ?? null) !== 'ipromise-handover-payload' || ($payload['version'] ?? null) !== 1 || ! is_array($payload['records'] ?? null)) {
            throw new InvalidArgumentException('This handover package payload is not recognized.');
        }

        return $payload;
    }
}

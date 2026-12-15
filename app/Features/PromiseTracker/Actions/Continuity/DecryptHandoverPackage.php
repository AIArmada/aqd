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
        try {
            $payload = $this->crypto->decrypt($package, $passphrase);
        } catch (InvalidArgumentException $exception) {
            if (str_starts_with($exception->getMessage(), 'The passphrase does not unlock')) {
                throw new RuntimeException($exception->getMessage(), previous: $exception);
            }

            throw $exception;
        }

        $this->assertPayloadShape($payload);

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function assertPayloadShape(array $payload): void
    {
        $profile = $payload['profile'] ?? null;
        $valid = ($payload['format'] ?? null) === 'ipromise-handover-payload'
            && ($payload['version'] ?? null) === 1
            && is_array($payload['records'] ?? null)
            && array_is_list($payload['records'])
            && is_array($profile)
            && is_string($profile['name'] ?? null)
            && is_string($profile['base_currency'] ?? null)
            && is_string($profile['timezone'] ?? null);

        if ($valid && isset($payload['trusted_contacts'])) {
            $valid = is_array($payload['trusted_contacts']) && array_is_list($payload['trusted_contacts']);
        }

        if ($valid && isset($payload['disclosure_note'])) {
            $valid = is_string($payload['disclosure_note']);
        }

        if ($valid) {
            foreach ($payload['records'] as $record) {
                if (! is_array($record)
                    || ! is_string($record['title'] ?? null)
                    || ! is_bool($record['is_archived'] ?? null)
                    || ! is_array($record['parties'] ?? null)
                    || ! is_array($record['obligations'] ?? null)) {
                    $valid = false;
                    break;
                }
                foreach ($record['obligations'] as $obligation) {
                    if (! is_array($obligation)) {
                        $valid = false;
                        break;
                    }
                    foreach (['movements', 'returns', 'instalments', 'reminders', 'evidence'] as $section) {
                        if (isset($obligation[$section]) && ! is_array($obligation[$section])) {
                            $valid = false;
                            break 2;
                        }
                    }
                }
            }
        }

        if (! $valid) {
            throw new InvalidArgumentException('This handover package payload is not recognized.');
        }
    }
}

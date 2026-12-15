<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Continuity;

use LogicException;

final readonly class OtpCodeHasher
{
    public function hash(string $subjectKey, string $code): string
    {
        return hash_hmac('sha256', $subjectKey.':'.$code, $this->key());
    }

    public function matches(string $subjectKey, string $code, string $expectedHash): bool
    {
        return hash_equals($this->hash($subjectKey, $code), $expectedHash);
    }

    private function key(): string
    {
        $key = (string) config('app.key', '');
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if (is_string($decoded) && $decoded !== '') {
                return $decoded;
            }
        }

        if ($key === '') {
            throw new LogicException('Continuity verification codes require an application encryption key.');
        }

        return $key;
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Billing;

final readonly class HmacBillingProvider implements BillingProvider
{
    public function isConfigured(): bool
    {
        return $this->key() !== null;
    }

    public function verifyWebhookSignature(string $payload, ?string $signature): bool
    {
        $key = $this->key();
        if ($key === null || $signature === null || $signature === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $payload, $key);

        return hash_equals($expected, strtolower(trim($signature)));
    }

    private function key(): ?string
    {
        $key = config('ipromise.billing.webhook_secret');

        return is_string($key) && $key !== '' ? $key : null;
    }
}

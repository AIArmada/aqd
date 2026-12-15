<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Billing;

interface BillingProvider
{
    public function isConfigured(): bool;

    public function verifyWebhookSignature(string $payload, ?string $signature): bool;
}

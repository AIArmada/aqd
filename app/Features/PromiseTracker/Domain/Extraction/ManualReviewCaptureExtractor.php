<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Extraction;

use App\Features\PromiseTracker\Domain\Enums\CaptureSource;
use App\Features\PromiseTracker\Domain\StringNormalizer;

final readonly class ManualReviewCaptureExtractor implements CaptureExtractor
{
    public function supports(CaptureSource $source): bool
    {
        return in_array($source, [CaptureSource::Image, CaptureSource::Voice], true);
    }

    public function extract(string $content, CaptureSource $source, ?string $partyName = null, ?string $filename = null): array
    {
        $description = StringNormalizer::optionalTrimmed($filename) ?? 'Awaiting manual review';

        $provenance = ['subject' => 'manual_review'];
        if ($partyName !== null) {
            $provenance['party'] = 'manual';
        }

        return [[
            'source' => $source->value,
            'partyName' => $partyName,
            'amount' => null,
            'currency' => null,
            'occurredOn' => null,
            'direction' => null,
            'description' => $description,
            'externalReference' => null,
            'fieldProvenance' => $provenance,
        ]];
    }
}

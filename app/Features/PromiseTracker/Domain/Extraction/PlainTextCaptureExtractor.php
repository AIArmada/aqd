<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Extraction;

use App\Features\PromiseTracker\Domain\Enums\CaptureSource;
use App\Features\PromiseTracker\Domain\Money\Currency;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Carbon;

final readonly class PlainTextCaptureExtractor implements CaptureExtractor
{
    private const int MAX_ITEMS = 200;

    public function supports(CaptureSource $source): bool
    {
        return in_array($source, [CaptureSource::Manual, CaptureSource::Voice, CaptureSource::Statement, CaptureSource::Csv], true);
    }

    public function extract(string $content, CaptureSource $source, ?string $partyName = null, ?string $filename = null): array
    {
        $items = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            if (count($items) >= self::MAX_ITEMS) {
                break;
            }
            $item = $this->parseLine(trim($line), $source, $partyName);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** @return array<string, mixed>|null */
    private function parseLine(string $line, CaptureSource $source, ?string $partyName): ?array
    {
        if ($line === '' || mb_strlen($line) > 2000) {
            return null;
        }

        $currency = null;
        if (preg_match_all('/\b([A-Z]{3})\b/', $line, $currencyMatches) !== false) {
            foreach ($currencyMatches[1] as $candidate) {
                if (Currency::isSupported($candidate)) {
                    $currency = $candidate;
                    break;
                }
            }
        }

        $occurredOn = null;
        $dateToken = null;
        if (preg_match('/\b(\d{4}-\d{2}-\d{2}|\d{2}\/\d{2}\/\d{4}|\d{1,2} [A-Z][a-z]{2} \d{4})\b/', $line, $dateMatch) === 1) {
            $dateToken = $dateMatch[0];
            $occurredOn = $this->parseDate($dateMatch[1]);
        }

        $amount = null;
        $searchLine = $dateToken === null ? $line : str_replace($dateToken, ' ', $line);
        if (preg_match('/(?<![\d.])(?:\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)(?![\d.])/', $searchLine, $amountMatch) === 1) {
            $amount = str_replace(',', '', $amountMatch[0]);
        }

        if ($amount === null) {
            return null;
        }

        $reference = null;
        if (preg_match('/\bREF[:#]?\s*([A-Za-z0-9-]{3,})\b/i', $line, $referenceMatch) === 1) {
            $reference = $referenceMatch[1];
        }

        $description = $line;
        foreach ([$currency, $amount, $occurredOn, $reference] as $token) {
            if (is_string($token) && $token !== '') {
                $description = str_replace($token, ' ', $description);
            }
        }
        $description = StringNormalizer::optionalTrimmed(preg_replace('/\s+/', ' ', $description) ?? '');
        if ($description !== null) {
            $description = trim($description, " \t|,-");
        }

        $label = $source === CaptureSource::Pdf ? 'extracted_pdf' : 'extracted_text';
        $provenance = [];
        if ($partyName !== null) {
            $provenance['party'] = 'manual';
        }
        $provenance['amount'] = $label;
        if ($currency !== null) {
            $provenance['currency'] = $label;
        }
        if ($occurredOn !== null) {
            $provenance['date'] = $label;
        }
        if ($description !== null && $description !== '') {
            $provenance['subject'] = $label;
        }
        if ($reference !== null) {
            $provenance['reference'] = $label;
        }

        return [
            'source' => $source->value,
            'partyName' => $partyName,
            'amount' => $amount,
            'currency' => $currency,
            'occurredOn' => $occurredOn,
            'direction' => null,
            'description' => $description === null || $description === '' ? null : $description,
            'externalReference' => $reference,
            'fieldProvenance' => $provenance,
        ];
    }

    private function parseDate(string $value): ?string
    {
        foreach (['Y-m-d', 'd/m/Y', 'd M Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
            } catch (\Throwable) {
                continue;
            }
            $errors = Carbon::getLastErrors();
            if ($date !== null && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->toDateString();
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Extraction;

use App\Features\PromiseTracker\Domain\Enums\CaptureSource;

final readonly class PdfTextCaptureExtractor implements CaptureExtractor
{
    private const int MAX_STREAM_BYTES = 2_000_000;

    public function __construct(private PlainTextCaptureExtractor $plainText) {}

    public function supports(CaptureSource $source): bool
    {
        return $source === CaptureSource::Pdf;
    }

    public function extract(string $content, CaptureSource $source, ?string $partyName = null, ?string $filename = null): array
    {
        $text = $this->extractText($content);

        return $this->plainText->extract($text, $source, $partyName, $filename);
    }

    private function extractText(string $pdf): string
    {
        if (! str_starts_with($pdf, '%PDF-')) {
            return '';
        }

        $lines = [];
        if (preg_match_all('/stream\r?\n(.*?)endstream/s', $pdf, $streams) !== false) {
            foreach ($streams[1] as $stream) {
                $decoded = @gzuncompress($stream);
                $candidate = is_string($decoded) && strlen($decoded) <= self::MAX_STREAM_BYTES ? $decoded : $stream;
                if (strlen($candidate) > self::MAX_STREAM_BYTES || ! str_contains($candidate, 'Tj') && ! str_contains($candidate, 'TJ')) {
                    continue;
                }
                if (preg_match_all('/\((?:[^()\\\\]|\\\\.)*\)/', $candidate, $strings) !== false) {
                    foreach ($strings[0] as $literal) {
                        $text = $this->unescapePdfString(substr($literal, 1, -1));
                        if ($text !== '') {
                            $lines[] = $text;
                        }
                    }
                }
            }
        }

        return implode("\n", $lines);
    }

    private function unescapePdfString(string $value): string
    {
        $value = str_replace(['\\(', '\\)', '\\\\', '\\n', '\\r'], ['(', ')', '\\', "\n", "\r"], $value);

        return trim($value);
    }
}

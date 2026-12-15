<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Imports;

use App\Features\PromiseTracker\Actions\Data\CaptureItemData;
use App\Features\PromiseTracker\Domain\Enums\CaptureSource;
use App\Features\PromiseTracker\Domain\Extraction\ManualReviewCaptureExtractor;
use App\Features\PromiseTracker\Domain\Extraction\PdfTextCaptureExtractor;
use App\Features\PromiseTracker\Domain\Extraction\PlainTextCaptureExtractor;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Validation\ValidationException;

final readonly class CreateCaptureFromExtraction
{
    public const int MAX_CONTENT_BYTES = 5_000_000;

    public const int MAX_ITEMS = 200;

    public function __construct(
        private readonly CreateCaptureItem $createCaptureItem,
        private readonly ManualReviewCaptureExtractor $manualReview,
        private readonly PdfTextCaptureExtractor $pdfText,
        private readonly PlainTextCaptureExtractor $plainText,
    ) {}

    /** @return list<ImportRow> */
    public function handle(User $user, FinancialProfile $profile, CaptureSource $source, string $content, ?string $partyName = null, ?string $filename = null): array
    {
        if (strlen($content) > self::MAX_CONTENT_BYTES) {
            throw ValidationException::withMessages(['extractFile' => 'This file is too large to extract safely.']);
        }

        $extractor = match (true) {
            $source === CaptureSource::Pdf => $this->pdfText,
            $source === CaptureSource::Image => $this->manualReview,
            $source === CaptureSource::Voice && trim($content) === '' => $this->manualReview,
            default => $this->plainText,
        };

        $items = array_slice($extractor->extract($content, $source, $partyName, $filename), 0, self::MAX_ITEMS);
        $rows = [];
        foreach ($items as $item) {
            $rows[] = $this->createCaptureItem->handle($user, $profile, CaptureItemData::fromInput($item));
        }

        return $rows;
    }
}

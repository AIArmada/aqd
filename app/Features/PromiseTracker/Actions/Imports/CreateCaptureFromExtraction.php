<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Imports;

use App\Features\PromiseTracker\Actions\Data\CaptureItemData;
use App\Features\PromiseTracker\Domain\Enums\CaptureSource;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use App\Features\PromiseTracker\Domain\Extraction\ManualReviewCaptureExtractor;
use App\Features\PromiseTracker\Domain\Extraction\PdfTextCaptureExtractor;
use App\Features\PromiseTracker\Domain\Extraction\PlainTextCaptureExtractor;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\PolicyEvidenceScanner;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
        private readonly PolicyEvidenceScanner $scanner,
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
        if ($items === []) {
            $items = $this->manualReview->extract($content, $source, $partyName, $filename);
        }
        [$originalPath, $originalStatus] = $this->retainOriginal($profile, $source, $content, $filename);
        $rows = [];
        try {
            foreach ($items as $item) {
                $rows[] = $this->createCaptureItem->handle($user, $profile, CaptureItemData::fromInput($item), $originalPath, $originalStatus);
            }
        } catch (\Throwable $exception) {
            if ($rows === [] && $originalPath !== null) {
                Storage::disk('private')->delete($originalPath);
            }

            throw $exception;
        }

        return $rows;
    }

    /** @return array{0: ?string, 1: ?string} */
    private function retainOriginal(FinancialProfile $profile, CaptureSource $source, string $content, ?string $filename): array
    {
        if (! in_array($source, [CaptureSource::Pdf, CaptureSource::Image, CaptureSource::Voice], true) || $content === '') {
            return [null, null];
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'capture-original');
        if ($tempPath === false) {
            throw ValidationException::withMessages(['extractFile' => 'The file could not be checked safely.']);
        }
        try {
            file_put_contents($tempPath, $content);
            $mime = $source === CaptureSource::Pdf ? 'application/pdf' : null;
            $scan = $this->scanner->scan($tempPath, $mime);
            if ($scan === QuarantineStatus::ScanRejected) {
                throw ValidationException::withMessages(['extractFile' => 'The file signature does not match its type, so it was not retained.']);
            }
            $extension = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
            $safeExtension = in_array($extension, ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'txt', 'webm', 'mp3', 'wav'], true) ? '.'.$extension : '';
            $path = 'capture-originals/'.$profile->getKey().'/'.Str::uuid().'/original'.$safeExtension;
            if (! Storage::disk('private')->put($path, $content)) {
                throw ValidationException::withMessages(['extractFile' => 'The file could not be retained safely.']);
            }

            return [$path, $scan->value];
        } finally {
            @unlink($tempPath);
        }
    }
}

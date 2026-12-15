<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Domain\Enums\CaptureSource;
use App\Features\PromiseTracker\Domain\Enums\EvidenceProvenance;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\Storage;

final readonly class CaptureOriginalPromoter
{
    public function __construct(private readonly ActivityLogger $activityLogger) {}

    public function promote(ImportRow $row, MoneyMovement $movement, User $actor): ?Attachment
    {
        if ($row->original_path === null || ! Storage::disk('private')->exists($row->original_path)) {
            return null;
        }
        if ($movement->attachments()->where('content_hash', $this->hashOf($row->original_path))->exists()) {
            return null;
        }

        $extension = strtolower(pathinfo($row->original_path, PATHINFO_EXTENSION));
        $targetPath = 'attachments/'.$row->batch->profile_id.'/'.$movement->obligation_id.'/'.($extension === '' ? 'capture-original' : 'capture-original.'.$extension);
        $bytes = Storage::disk('private')->get($row->original_path);
        if ($bytes === null || ! Storage::disk('private')->put($targetPath, $bytes)) {
            return null;
        }

        try {
            $source = CaptureSource::tryFrom($row->source) ?? CaptureSource::Manual;
            $attachment = $movement->attachments()->create([
                'profile_id' => $row->batch->profile_id,
                'attachable_type' => $movement->getMorphClass(),
                'attachable_id' => $movement->getKey(),
                'disk_path' => $targetPath,
                'link_url' => null,
                'original_name' => basename($targetPath),
                'mime' => Storage::disk('private')->mimeType($targetPath) ?: 'application/octet-stream',
                'size_bytes' => strlen($bytes),
                'category' => match ($source) {
                    CaptureSource::Pdf, CaptureSource::Statement => AttachmentCategory::Statement,
                    CaptureSource::Image => AttachmentCategory::Photo,
                    CaptureSource::Voice => AttachmentCategory::Message,
                    default => AttachmentCategory::Receipt,
                },
                'content_hash' => hash('sha256', $bytes),
                'provenance' => $source === CaptureSource::Voice ? EvidenceProvenance::Recollection : EvidenceProvenance::SupportingDocument,
                'is_shared' => false,
                'quarantine_status' => $row->original_quarantine_status,
                'recorded_by' => $actor->getKey(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            Storage::disk('private')->delete($targetPath);

            throw $exception;
        }

        $this->activityLogger->record(
            $row->batch->profile,
            $actor,
            $attachment,
            'evidence_attached',
            after: [
                'attachment_id' => $attachment->getKey(),
                'category' => $attachment->category->value,
                'provenance' => $attachment->provenance->value,
                'is_shared' => false,
                'quarantine_status' => $attachment->quarantine_status->value,
                'promoted_from_import_row_id' => $row->getKey(),
                'parent_type' => $movement->getMorphClass(),
                'parent_id' => $movement->getKey(),
            ],
        );

        return $attachment;
    }

    private function hashOf(string $path): string
    {
        return hash('sha256', (string) Storage::disk('private')->get($path));
    }
}

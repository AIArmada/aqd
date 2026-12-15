<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Attachments;

use App\Features\PromiseTracker\Models\Attachment;

final readonly class AttachmentDownloadPolicy
{
    public function canDownload(Attachment $attachment): bool
    {
        return $attachment->quarantine_status->isDownloadableFor($attachment->mime, $attachment->link_url !== null);
    }
}

<?php

declare(strict_types=1);

namespace App\Features\Aqd\Domain\Attachments;

use App\Features\Aqd\Models\Attachment;

final readonly class AttachmentDownloadPolicy
{
    public function canDownload(Attachment $attachment): bool
    {
        return $attachment->quarantine_status->isDownloadableFor($attachment->mime, $attachment->link_url !== null);
    }
}

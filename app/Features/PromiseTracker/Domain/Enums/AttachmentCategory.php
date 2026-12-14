<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum AttachmentCategory: string
{
    case Agreement = 'agreement';
    case Receipt = 'receipt';
    case Statement = 'statement';
    case Message = 'message';
    case Photo = 'photo';
    case Other = 'other';
}

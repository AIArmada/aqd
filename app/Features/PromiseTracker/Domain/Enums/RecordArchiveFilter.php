<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum RecordArchiveFilter: string
{
    case Active = 'active';
    case Open = 'open';
    case Paused = 'paused';
    case Disputed = 'disputed';
    case Settled = 'settled';
    case DueSoon = 'due-soon';
    case Overdue = 'overdue';
    case Proposed = 'proposed';
    case Returns = 'returns';
    case Instalments = 'instalments';
    case Archived = 'archived';
    case All = 'all';

    public function label(): string
    {
        return match ($this) {
            self::DueSoon => 'Due soon',
            self::Proposed => 'Proposed movements',
            self::Returns => 'Open item or time obligations',
            self::Instalments => 'Unpaid instalments',
            default => ucfirst($this->value),
        };
    }
}

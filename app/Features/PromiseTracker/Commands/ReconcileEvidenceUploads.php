<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Commands;

use App\Features\PromiseTracker\Actions\Evidence\ReconcileEvidenceUploads as ReconcileEvidenceUploadsAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('evidence:reconcile-uploads')]
#[Description('Reconcile committed and rolled-back private evidence uploads')]
class ReconcileEvidenceUploads extends Command
{
    public function handle(ReconcileEvidenceUploadsAction $reconcile): int
    {
        return $reconcile->handle() === 0 ? self::SUCCESS : self::FAILURE;
    }
}

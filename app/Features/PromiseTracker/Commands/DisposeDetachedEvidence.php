<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Commands;

use App\Features\PromiseTracker\Actions\Evidence\DisposeDetachedEvidence as DisposeDetachedEvidenceAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('evidence:dispose-detached')]
#[Description('Dispose of detached evidence files and retry pending failures')]
class DisposeDetachedEvidence extends Command
{
    public function handle(DisposeDetachedEvidenceAction $dispose): int
    {
        $failures = $dispose->handle();

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}

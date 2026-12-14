<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Staff;

use App\Features\PromiseTracker\Domain\Enums\SupportCaseStatus;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class CloseSupportCase
{
    public function __construct(private SupportAuditLogger $auditLogger) {}

    public function handle(User $actor, SupportCase $case): SupportCase
    {
        return DB::transaction(function () use ($actor, $case): SupportCase {
            $actor = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            $lockedCase = SupportCase::query()->whereKey($case->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $lockedCase);

            if (! $lockedCase->isOpen()) {
                throw ValidationException::withMessages(['case' => 'Only an open support case can be closed.']);
            }

            $lockedCase->forceFill(['status' => SupportCaseStatus::Closed, 'closed_at' => now(), 'closed_by' => $actor->getKey()])->save();
            $this->auditLogger->record($actor, 'support_case.closed', $lockedCase, $lockedCase->profile, $lockedCase);

            return $lockedCase->refresh();
        }, attempts: 3);
    }
}

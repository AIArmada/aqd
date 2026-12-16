<?php

declare(strict_types=1);

namespace App\Features\Aqd\Policies;

use App\Features\Aqd\Models\SupportAuditEntry;
use App\Features\Aqd\Models\User;

class SupportAuditEntryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('supportAudit.viewAny');
    }

    public function view(User $user, SupportAuditEntry $supportAuditEntry): bool
    {
        return $user->can('supportAudit.viewAny');
    }
}

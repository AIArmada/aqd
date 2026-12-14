<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Staff;

use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\CommerceSupport\Data\RecordReference;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class RevokeStaffRole
{
    public function __construct(private SupportAuditLogger $auditLogger, private RoleAdministrationApi $roles) {}

    public function handle(User $actor, User $target, string $roleName): void
    {
        Gate::forUser($actor)->authorize('staffAccess.assign');

        if (! in_array($roleName, User::STAFF_ROLES, true)) {
            throw ValidationException::withMessages(['role' => 'Only seeded staff roles can be revoked.']);
        }

        $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();

        if ($role === null) {
            throw ValidationException::withMessages(['role' => 'The user does not have the selected seeded staff role.']);
        }

        DB::transaction(function () use ($actor, $roleName, $role, $target): void {
            $accounts = User::query()->whereKey([$actor->getKey(), $target->getKey()])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $accounts->get($actor->getKey());
            $lockedTarget = $accounts->get($target->getKey());
            abort_unless($actor instanceof User, 403);
            abort_unless($lockedTarget instanceof User, 404);
            Gate::forUser($actor)->authorize('staffAccess.assign');

            if ($roleName === 'security_admin' && $actor->getKey() === $lockedTarget->getKey()) {
                throw ValidationException::withMessages(['role' => __('staff.security_admin_self_revoke')]);
            }

            if (! $lockedTarget->hasRole($role, 'web')) {
                throw ValidationException::withMessages(['role' => 'The user does not have the selected seeded staff role.']);
            }

            $this->roles->revokeRole(
                new RecordReference($lockedTarget->getMorphClass(), (string) $lockedTarget->getKey()),
                (string) $role->name,
            );
            $this->auditLogger->record($actor, 'staff.role.revoked', subject: $lockedTarget, metadata: ['result' => $roleName]);
        }, attempts: 3);
    }
}

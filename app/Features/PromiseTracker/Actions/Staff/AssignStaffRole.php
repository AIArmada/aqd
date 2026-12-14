<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Staff;

use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\CommerceSupport\Data\RecordReference;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class AssignStaffRole
{
    public function __construct(private SupportAuditLogger $auditLogger, private RoleAdministrationApi $roles) {}

    public function handle(User $actor, User $target, string $roleName): void
    {
        Gate::forUser($actor)->authorize('staffAccess.assign');

        if (! in_array($roleName, User::STAFF_ROLES, true)) {
            throw ValidationException::withMessages(['role' => 'Only seeded staff roles can be assigned.']);
        }

        DB::transaction(function () use ($actor, $roleName, $target): void {
            $accounts = User::query()->whereKey([$actor->getKey(), $target->getKey()])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $accounts->get($actor->getKey());
            $lockedTarget = $accounts->get($target->getKey());
            abort_unless($actor instanceof User, 403);
            abort_unless($lockedTarget instanceof User, 404);
            Gate::forUser($actor)->authorize('staffAccess.assign');

            if (! $lockedTarget->hasVerifiedEmail() || $lockedTarget->email !== $target->email) {
                throw ValidationException::withMessages(['email' => __('staff.account_unavailable')]);
            }

            $assigned = $this->roles->assignExistingRole(
                new RecordReference($lockedTarget->getMorphClass(), (string) $lockedTarget->getKey()),
                $roleName,
                'web',
                null,
            );

            if (! $assigned) {
                throw ValidationException::withMessages(['role' => 'The selected staff role could not be assigned.']);
            }

            $this->auditLogger->record($actor, 'staff.role.assigned', subject: $lockedTarget, metadata: ['result' => $roleName]);
        }, attempts: 3);
    }
}

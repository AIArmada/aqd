<?php

declare(strict_types=1);

namespace Database\Seeders;

use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\CommerceSupport\Data\RecordReference;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Seeder;

class StaffRolesAndPermissionsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $rolePermissions = [
            'support_agent' => [
                'profile.lookup', 'profile.viewSummary', 'supportCase.viewAny', 'supportCase.view',
                'supportCase.create', 'supportCase.update', 'supportAccess.request',
                'profileRecord.view', 'profileMember.view', 'profileInvite.revoke',
            ],
            'support_lead' => [
                'profile.lookup', 'profile.viewSummary', 'supportCase.viewAny', 'supportCase.view',
                'supportCase.create', 'supportCase.update', 'supportAccess.request',
                'profileRecord.view', 'profileMember.view', 'profileInvite.revoke',
                'supportAccess.approve', 'supportAccess.revoke', 'supportAudit.viewAny',
                'accountDeletionReview.viewAny', 'accountDeletionReview.review',
            ],
            'support_auditor' => ['supportAudit.viewAny'],
            'security_admin' => ['staffAccess.viewAny', 'staffAccess.assign'],
        ];

        $roles = app(RoleAdministrationApi::class);
        $roleIds = [];

        foreach ($rolePermissions as $roleName => $permissionNames) {
            $roleIds[$roleName] = $roles->ensureRole($roleName, 'web', null, $permissionNames, prune: true)->id;
        }

        if (app()->environment('local', 'testing')) {
            $user = User::query()->where('email', 'test@example.com')->first();

            if ($user !== null) {
                $roles->syncUserRoles(
                    new RecordReference($user->getMorphClass(), (string) $user->getKey()),
                    [$roleIds['support_lead'], $roleIds['security_admin']],
                    'web',
                    false,
                    'all',
                    null,
                    false,
                );
            }
        }
    }
}

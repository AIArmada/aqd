<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use App\Features\PromiseTracker\Actions\Auth\DeleteUserAccount;
use App\Features\PromiseTracker\Actions\Staff\AssignStaffRole;
use App\Features\PromiseTracker\Actions\Staff\RevokeStaffRole;
use App\Features\PromiseTracker\Domain\Queries\AccountDeletionReadiness;
use App\Features\PromiseTracker\EntryPoints\Filament\Resources\StaffUsers\Pages\ManageStaffUsers;
use App\Features\PromiseTracker\EntryPoints\Filament\Widgets\RecentSupportAuditEntries;
use App\Features\PromiseTracker\EntryPoints\Filament\Widgets\SupportOverview;
use App\Features\PromiseTracker\Models\SupportAuditEntry;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use Database\Seeders\StaffRolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

function adminSecurityUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findByName($role, 'web'));
    $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();

    return $user;
}

beforeEach(function (): void {
    $this->seed(StaffRolesAndPermissionsSeeder::class);
});

test('only security admin can assign or revoke seeded staff roles', function () {
    $lead = adminSecurityUser('support_lead');
    $securityAdmin = adminSecurityUser('security_admin');
    $target = User::factory()->create();

    expect(fn () => app(AssignStaffRole::class)->handle($lead, $target, 'support_agent'))
        ->toThrow(AuthorizationException::class);

    app(AssignStaffRole::class)->handle($securityAdmin, $target, 'support_agent');
    expect($target->fresh()->hasRole('support_agent', 'web'))->toBeTrue();

    expect(fn () => app(AssignStaffRole::class)->handle($securityAdmin, $target, 'super_admin'))
        ->toThrow(ValidationException::class);

    app(RevokeStaffRole::class)->handle($securityAdmin, $target, 'support_agent');
    expect($target->fresh()->hasAnyRole(User::STAFF_ROLES, 'web'))->toBeFalse();
});

test('the staff seeder creates only the settled permission map for web guard roles', function () {
    $expectedPermissions = [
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

    foreach ($expectedPermissions as $roleName => $permissionNames) {
        $role = Role::findByName($roleName, 'web');

        expect($role->permissions->pluck('name')->sort()->values()->all())
            ->toBe(collect($permissionNames)->sort()->values()->all());
    }
});

test('authz impersonation endpoints and role resources are not exposed', function () {
    $impersonationPaths = [
        '/authz/leave-impersonation',
        '/filament-authz/impersonate/123',
        '/filament-authz/impersonate/leave',
    ];

    foreach ($impersonationPaths as $path) {
        $this->post($path)->assertNotFound();
    }

    $this->get('/admin/authz/roles')->assertNotFound();
    $this->get('/admin/authz/permissions')->assertNotFound();

    $staff = adminSecurityUser('support_agent');

    foreach ($impersonationPaths as $path) {
        $this->actingAs($staff, 'web')->post($path)->assertNotFound();
    }
});

test('the web session guard signs remember cookies with the application key', function () {
    $guard = Auth::guard('web');

    expect($guard)->toBeInstanceOf(SessionGuard::class);

    if (! $guard instanceof SessionGuard) {
        throw new RuntimeException('The web guard is not a session guard.');
    }

    expect($guard->hashPasswordForCookie('password-hash-for-test'))
        ->toBe(hash_hmac('sha256', 'password-hash-for-test', (string) config('app.key')));
});

test('support audit entries can only be created through the logger', function () {
    $lead = adminSecurityUser('support_lead');

    expect(fn () => SupportAuditEntry::create([
        'actor_id' => $lead->getKey(),
        'action' => 'direct.create.attempt',
        'metadata' => [],
        'created_at' => now(),
    ]))->toThrow(LogicException::class);

    $entry = app(SupportAuditLogger::class)->record($lead, 'test.logger.created');

    expect($entry->exists)->toBeTrue()
        ->and($entry->action)->toBe('test.logger.created');
});

test('support audit logger rejects non scalar metadata values', function () {
    $lead = adminSecurityUser('support_lead');
    $logger = app(SupportAuditLogger::class);

    foreach ([
        ['resource' => ['nested' => 'private']],
        ['count' => new stdClass],
        ['count' => 1.5],
    ] as $metadata) {
        expect(fn () => $logger->record($lead, 'test.invalid.metadata', metadata: $metadata))
            ->toThrow(InvalidArgumentException::class);
    }
});

test('filament authz config contains only settings used without its plugin', function () {
    expect(require config_path('filament-authz.php'))
        ->toBe(['impersonate' => ['enabled' => false]]);
});

test('audit entries cannot be updated or deleted and have no write routes', function () {
    $lead = adminSecurityUser('support_lead');
    $entry = app(SupportAuditLogger::class)->record($lead, 'test.immutable');

    expect(fn () => $entry->forceFill(['action' => 'tampered'])->save())
        ->toThrow(LogicException::class);
    expect(fn () => $entry->delete())->toThrow(LogicException::class);

    $this->actingAs($lead, 'web')->withSession([
        'staff_mfa_verified_user_id' => (string) $lead->getKey(),
        'staff_mfa_verified_secret_hash' => hash('sha256', (string) $lead->getAppAuthenticationSecret()),
        'staff_mfa_verified_at' => now()->timestamp,
    ])->get("/admin/support-audit-entries/{$entry->getKey()}/edit")->assertNotFound();

    $this->put("/admin/support-audit-entries/{$entry->getKey()}")->assertNotFound();
    $this->delete("/admin/support-audit-entries/{$entry->getKey()}")->assertNotFound();
});

test('database trigger rejects bulk audit updates', function () {
    $lead = adminSecurityUser('support_lead');
    $entry = app(SupportAuditLogger::class)->record($lead, 'test.bulk.update');

    expect(fn () => SupportAuditEntry::query()->whereKey($entry->getKey())->update(['action' => 'bulk tampered']))
        ->toThrow(QueryException::class);
});

test('database trigger rejects bulk audit deletes', function () {
    $lead = adminSecurityUser('support_lead');
    $entry = app(SupportAuditLogger::class)->record($lead, 'test.bulk.delete');

    expect(fn () => SupportAuditEntry::query()->whereKey($entry->getKey())->delete())
        ->toThrow(QueryException::class);
});

test('staff pages render no password, two factor, token, payment, or terms secrets', function () {
    $admin = adminSecurityUser('security_admin');
    $admin->forceFill([
        'password' => 'password-marker',
        'two_factor_secret' => 'fortify-secret-marker',
        'two_factor_recovery_codes' => 'fortify-recovery-marker',
    ])->save();
    $admin->makeVisible(['password', 'two_factor_secret', 'two_factor_recovery_codes']);

    $this->actingAs($admin, 'web')->withSession([
        'staff_mfa_verified_user_id' => (string) $admin->getKey(),
        'staff_mfa_verified_secret_hash' => hash('sha256', (string) $admin->getAppAuthenticationSecret()),
        'staff_mfa_verified_at' => now()->timestamp,
    ])->get('/admin/staff-users')->assertOk()
        ->assertDontSee('password-marker')
        ->assertDontSee('fortify-secret-marker')
        ->assertDontSee('fortify-recovery-marker')
        ->assertDontSee('password')
        ->assertDontSee('two_factor')
        ->assertDontSee('token_hash')
        ->assertDontSee('details_encrypted')
        ->assertDontSee('terms_hash');
});

test('active staff cannot delete an account instead of completing authorized offboarding', function () {
    $staff = adminSecurityUser('support_agent');
    $security = adminSecurityUser('security_admin');

    expect(app(AccountDeletionReadiness::class)->blockers($staff))->toContain('app.account_deletion_staff_review');
    expect(fn () => app(DeleteUserAccount::class)->handle($staff))->toThrow(ValidationException::class);
    expect($staff->fresh()->hasRole('support_agent', 'web'))->toBeTrue();

    app(RevokeStaffRole::class)->handle($security, $staff, 'support_agent');

    expect(app(AccountDeletionReadiness::class)->blockers($staff))->not->toContain('app.account_deletion_staff_review');
    app(DeleteUserAccount::class)->handle($staff);
    expect($staff->fresh())->toBeNull()
        ->and(SupportAuditEntry::query()->where('action', 'staff.role.revoked')->where('subject_id', $staff->getKey())->exists())->toBeTrue();
});

test('security administrators cannot remove their own security administration role', function () {
    $admin = adminSecurityUser('security_admin');
    $replacement = adminSecurityUser('security_admin');

    expect(fn () => app(RevokeStaffRole::class)->handle($admin, $admin, 'security_admin'))->toThrow(ValidationException::class);
    expect($admin->fresh()->hasRole('security_admin', 'web'))->toBeTrue()
        ->and(SupportAuditEntry::query()->where('action', 'staff.role.revoked')->exists())->toBeFalse();

    app(RevokeStaffRole::class)->handle($replacement, $admin, 'security_admin');

    expect($admin->fresh()->hasRole('security_admin', 'web'))->toBeFalse()
        ->and($replacement->fresh()->hasRole('security_admin', 'web'))->toBeTrue();
});

test('staff dashboard widgets respect each underlying resource permission', function (string $role, bool $support, bool $audit) {
    $staff = adminSecurityUser($role);

    $this->actingAs($staff, 'web')->withSession([
        'staff_mfa_verified_user_id' => (string) $staff->getKey(),
        'staff_mfa_verified_secret_hash' => hash('sha256', (string) $staff->getAppAuthenticationSecret()),
        'staff_mfa_verified_at' => now()->timestamp,
    ]);

    expect(SupportOverview::canView())->toBe($support)
        ->and(RecentSupportAuditEntries::canView())->toBe($audit);

    $response = $this->get('/admin')->assertOk();

    if ($support) {
        Livewire::withoutLazyLoading()->test(SupportOverview::class)->assertSee('Open cases');
    } else {
        $response->assertDontSee('Open cases')->assertDontSee('Pending access requests');
        Livewire::withoutLazyLoading()->test(SupportOverview::class)->assertForbidden();
    }
})->with([
    ['support_agent', true, false],
    ['support_lead', true, true],
    ['support_auditor', false, true],
    ['security_admin', false, false],
]);

test('staff provisioning requires a verified account and rejects stale email identity', function () {
    $admin = adminSecurityUser('security_admin');
    $unverified = User::factory()->unverified()->create();
    expect(fn () => app(AssignStaffRole::class)->handle($admin, $unverified, 'support_agent'))->toThrow(ValidationException::class);

    $target = User::factory()->create();
    $stale = $target->fresh();
    $target->update(['email' => 'changed-staff-address@example.test']);
    expect(fn () => app(AssignStaffRole::class)->handle($admin, $stale, 'support_agent'))->toThrow(ValidationException::class);

    expect($unverified->fresh()->hasAnyRole(User::STAFF_ROLES, 'web'))->toBeFalse()
        ->and($target->fresh()->hasAnyRole(User::STAFF_ROLES, 'web'))->toBeFalse();
});

test('security administrator can provision a verified nonstaff account from the native staff page', function () {
    $admin = adminSecurityUser('security_admin');
    $target = User::factory()->create();

    $this->actingAs($admin, 'web')->withSession([
        'staff_mfa_verified_user_id' => (string) $admin->getKey(),
        'staff_mfa_verified_secret_hash' => hash('sha256', (string) $admin->getAppAuthenticationSecret()),
        'staff_mfa_verified_at' => now()->timestamp,
    ])->get('/admin/staff-users')->assertOk()->assertSee('Provision staff access');

    Livewire::test(ManageStaffUsers::class)
        ->callAction('provisionStaff', data: ['email' => $target->email, 'role_name' => 'support_agent'])
        ->assertHasNoActionErrors();

    expect($target->fresh()->hasRole('support_agent', 'web'))->toBeTrue()
        ->and(SupportAuditEntry::query()->where('action', 'staff.role.assigned')->where('subject_id', $target->getKey())->exists())->toBeTrue();
});

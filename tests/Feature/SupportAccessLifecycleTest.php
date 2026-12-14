<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use App\Features\PromiseTracker\Actions\Staff\ApproveSupportAccess;
use App\Features\PromiseTracker\Actions\Staff\AssignStaffRole;
use App\Features\PromiseTracker\Actions\Staff\CloseSupportCase;
use App\Features\PromiseTracker\Actions\Staff\OpenSupportCase;
use App\Features\PromiseTracker\Actions\Staff\RequestSupportAccess;
use App\Features\PromiseTracker\Actions\Staff\RevokeProfileInvite;
use App\Features\PromiseTracker\Actions\Staff\RevokeStaffRole;
use App\Features\PromiseTracker\Actions\Staff\RevokeSupportAccess;
use App\Features\PromiseTracker\Domain\Enums\SupportAccessGrantStatus;
use App\Features\PromiseTracker\Domain\Enums\SupportCaseStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileInvite;
use App\Features\PromiseTracker\Models\SupportAuditEntry;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use Database\Seeders\StaffRolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

function lifecycleStaffUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findByName($role, 'web'));

    return $user;
}

beforeEach(function (): void {
    $this->seed(StaffRolesAndPermissionsSeeder::class);
});

test('case and grant lifecycle rejects self approval and limits approved access to one hour', function () {
    $requester = lifecycleStaffUser('support_agent');
    $approver = lifecycleStaffUser('support_lead');
    $profile = FinancialProfile::factory()->create();

    $case = app(OpenSupportCase::class)->handle($requester, $profile, 'Customer callback', 'Confirm profile ownership before investigating.');
    expect($case->status)->toBe(SupportCaseStatus::Open);

    $grant = app(RequestSupportAccess::class)->handle($requester, $case);
    expect($grant->status)->toBe(SupportAccessGrantStatus::Pending);

    expect(fn () => app(ApproveSupportAccess::class)->handle($requester, $grant))
        ->toThrow(ValidationException::class);

    $approved = app(ApproveSupportAccess::class)->handle($approver, $grant, 60);
    expect($approved->status)->toBe(SupportAccessGrantStatus::Approved)
        ->and($approved->isActive())->toBeTrue()
        ->and($approved->expires_at->diffInMinutes(now()))->toBeLessThanOrEqual(60);

    $this->travel(61)->minutes();
    expect($approved->fresh()->isActive())->toBeFalse();

    $this->artisan('support-access:expire')->assertExitCode(0);
    expect($approved->fresh()->status)->toBe(SupportAccessGrantStatus::Expired);
});

test('revoking a grant and closing its case each remove profile access', function () {
    $requester = lifecycleStaffUser('support_agent');
    $lead = lifecycleStaffUser('support_lead');
    $profile = FinancialProfile::factory()->create();
    $case = app(OpenSupportCase::class)->handle($requester, $profile, 'Access check', 'Review one profile.');
    $grant = app(RequestSupportAccess::class)->handle($requester, $case);
    $approved = app(ApproveSupportAccess::class)->handle($lead, $grant);

    $revoked = app(RevokeSupportAccess::class)->handle($lead, $approved);
    expect($revoked->status)->toBe(SupportAccessGrantStatus::Revoked)
        ->and($revoked->fresh()->isActive())->toBeFalse();

    $secondGrant = app(RequestSupportAccess::class)->handle($requester, $case);
    $approvedSecond = app(ApproveSupportAccess::class)->handle($lead, $secondGrant);
    $closedCase = app(CloseSupportCase::class)->handle($lead, $case);

    expect($closedCase->status)->toBe(SupportCaseStatus::Closed)
        ->and($approvedSecond->fresh()->isActive())->toBeFalse()
        ->and($closedCase->activeGrant())->toBeNull();

    expect(SupportAuditEntry::query()->whereIn('action', [
        'support_case.opened', 'support_access.requested', 'support_access.approved', 'support_access.revoked', 'support_case.closed',
    ])->count())->toBeGreaterThanOrEqual(7);
});

test('closed cases cannot receive new access requests', function () {
    $requester = lifecycleStaffUser('support_agent');
    $lead = lifecycleStaffUser('support_lead');
    $case = SupportCase::factory()->create(['opened_by' => $requester->getKey()]);
    app(CloseSupportCase::class)->handle($lead, $case);

    expect(fn () => app(RequestSupportAccess::class)->handle($requester, $case->fresh()))
        ->toThrow(AuthorizationException::class);
});

test('staff role mutations require security authorization and preserve the audit trail', function (): void {
    $security = lifecycleStaffUser('security_admin');
    $agent = lifecycleStaffUser('support_agent');
    $target = User::factory()->create();

    expect(fn () => app(AssignStaffRole::class)->handle($agent, $target, 'support_lead'))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(AssignStaffRole::class)->handle($security, $target, 'unseeded'))
        ->toThrow(ValidationException::class);

    app(AssignStaffRole::class)->handle($security, $target, 'support_lead');

    expect($target->fresh()->hasRole('support_lead', 'web'))->toBeTrue();

    expect(fn () => app(RevokeStaffRole::class)->handle($agent, $target, 'support_lead'))
        ->toThrow(AuthorizationException::class);

    app(RevokeStaffRole::class)->handle($security, $target, 'support_lead');

    expect($target->fresh()->hasRole('support_lead', 'web'))->toBeFalse()
        ->and(SupportAuditEntry::query()->where('action', 'staff.role.assigned')->count())->toBe(1)
        ->and(SupportAuditEntry::query()->where('action', 'staff.role.revoked')->count())->toBe(1);
});

test('revoked staff cannot mutate support cases or grants using a previously authorized user instance', function () {
    $security = lifecycleStaffUser('security_admin');
    $agent = lifecycleStaffUser('support_agent');
    $lead = lifecycleStaffUser('support_lead');
    $profile = FinancialProfile::factory()->create();
    $case = app(OpenSupportCase::class)->handle($agent, $profile, 'First case', 'Scoped access.');
    $approved = app(ApproveSupportAccess::class)->handle($lead, app(RequestSupportAccess::class)->handle($agent, $case));
    $pendingCase = app(OpenSupportCase::class)->handle($agent, $profile, 'Second case', 'Scoped access.');
    $pending = app(RequestSupportAccess::class)->handle($agent, $pendingCase);
    $invite = ProfileInvite::factory()->create(['profile_id' => $profile->getKey(), 'invited_by' => $profile->owner_user_id]);

    expect($agent->can('supportCase.create'))->toBeTrue()
        ->and($lead->can('supportAccess.approve'))->toBeTrue();

    app(RevokeStaffRole::class)->handle($security, $agent, 'support_agent');
    app(RevokeStaffRole::class)->handle($security, $lead, 'support_lead');

    expect(fn () => app(OpenSupportCase::class)->handle($agent, $profile, 'Unauthorized case', 'Stale actor.'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RequestSupportAccess::class)->handle($agent, $case))->toThrow(AuthorizationException::class)
        ->and(fn () => app(CloseSupportCase::class)->handle($agent, $case))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RevokeProfileInvite::class)->handle($agent, $invite, $case))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ApproveSupportAccess::class)->handle($lead, $pending))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RevokeSupportAccess::class)->handle($lead, $approved))->toThrow(AuthorizationException::class);

    expect($case->fresh()->status)->toBe(SupportCaseStatus::Open)
        ->and($approved->fresh()->status)->toBe(SupportAccessGrantStatus::Approved)
        ->and($pending->fresh()->status)->toBe(SupportAccessGrantStatus::Pending)
        ->and($invite->fresh()->revoked_at)->toBeNull()
        ->and(SupportCase::query()->where('profile_id', $profile->getKey())->count())->toBe(2);
});

test('revoked security administrators cannot change roles using a stale account instance', function () {
    $security = lifecycleStaffUser('security_admin');
    $stale = lifecycleStaffUser('security_admin');
    $target = lifecycleStaffUser('support_agent');

    expect($stale->can('staffAccess.assign'))->toBeTrue();
    app(RevokeStaffRole::class)->handle($security, $stale, 'security_admin');

    expect(fn () => app(AssignStaffRole::class)->handle($stale, $target, 'support_lead'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RevokeStaffRole::class)->handle($stale, $target, 'support_agent'))->toThrow(AuthorizationException::class)
        ->and($target->fresh()->hasRole('support_agent', 'web'))->toBeTrue()
        ->and($target->fresh()->hasRole('support_lead', 'web'))->toBeFalse()
        ->and(SupportAuditEntry::query()->where('actor_id', $stale->getKey())->count())->toBe(0);
});

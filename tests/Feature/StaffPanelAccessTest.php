<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\SupportAccessGrantStatus;
use App\Features\PromiseTracker\EntryPoints\Http\Middleware\EnsureFreshStaffMfa;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ProfileInvite;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use Database\Seeders\StaffRolesAndPermissionsSeeder;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Symfony\Component\HttpFoundation\Response;

pest()->use(RefreshDatabase::class);

function staffPanelUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findByName($role, 'web'));

    return $user;
}

beforeEach(function (): void {
    $this->seed(StaffRolesAndPermissionsSeeder::class);
});

test('panel access requires verified email, a seeded staff role, and the admin panel id', function () {
    $panel = Filament::getPanel('admin');
    if (! $panel instanceof Panel) {
        throw new RuntimeException('The admin panel is not registered.');
    }

    $unverified = User::factory()->unverified()->create();
    $unverified->assignRole(Role::findByName('support_agent', 'web'));
    expect($unverified->canAccessPanel($panel))->toBeFalse();

    $customer = User::factory()->create();
    $customerProfile = $customer->financialProfiles()->firstOrFail();
    expect($customer->canAccessPanel($panel))->toBeFalse();

    foreach ([MemberRole::Editor, MemberRole::Viewer] as $memberRole) {
        $member = User::factory()->create();
        ProfileMember::query()->forceCreate([
            'profile_id' => $customerProfile->getKey(),
            'user_id' => $member->getKey(),
            'role' => $memberRole,
            'accepted_at' => now(),
        ]);
        expect($member->canAccessPanel($panel))->toBeFalse();
    }

    foreach (User::STAFF_ROLES as $staffRole) {
        expect(staffPanelUser($staffRole)->canAccessPanel($panel))->toBeTrue();
    }

    expect(staffPanelUser('support_agent')->canAccessPanel(Panel::make()->id('other')))->toBeFalse();
});

test('guest requests reach the admin login and unverified customers cannot open the panel', function () {
    $this->get('/admin')->assertRedirect(route('filament.admin.auth.login'));

    $customer = User::factory()->create();
    $this->actingAs($customer, 'web')->get('/admin')->assertForbidden();
});

test('factory-created staff with missing app authentication attributes are sent to MFA setup', function () {
    $staff = staffPanelUser('support_agent');

    expect(array_key_exists('app_authentication_secret', $staff->getAttributes()))->toBeFalse()
        ->and(array_key_exists('app_authentication_recovery_codes', $staff->getAttributes()))->toBeFalse();

    $this->actingAs($staff, 'web')
        ->get('/admin')
        ->assertRedirect(route('filament.admin.auth.multi-factor-authentication.set-up-required'));
});

test('partial user selections safely return missing app authentication attributes', function () {
    $user = User::factory()->create();
    $partialUser = User::query()->select('id')->findOrFail($user->getKey());

    expect($partialUser->getAppAuthenticationSecret())->toBeNull()
        ->and($partialUser->getAppAuthenticationRecoveryCodes())->toBeNull();
});

test('staff sessions must pass a fresh native TOTP challenge and enroll before panel access', function () {
    $staff = staffPanelUser('support_agent');
    $staff->forceFill(['two_factor_confirmed_at' => now()])->save();

    $this->actingAs($staff, 'web')->get('/admin')->assertRedirect(route('filament.admin.auth.multi-factor-authentication.set-up-required'));

    $staff->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();

    $this->actingAs($staff, 'web')->get('/admin')->assertRedirect(route('staff.mfa.challenge'));

    $this->withSession([
        'staff_mfa_verified_user_id' => (string) $staff->getKey(),
        'staff_mfa_verified_secret_hash' => hash('sha256', (string) $staff->getAppAuthenticationSecret()),
        'staff_mfa_verified_at' => now()->timestamp,
    ])->actingAs($staff, 'web')->get('/admin')->assertOk();
});

test('the external freshness challenge accepts and consumes native recovery codes', function () {
    $staff = staffPanelUser('support_agent');
    $staff->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $staff->saveAppAuthenticationRecoveryCodes([Hash::make('one-use-recovery-code')]);

    $this->actingAs($staff, 'web')->post(route('staff.mfa.verify'), [
        'recovery_code' => 'one-use-recovery-code',
    ])->assertRedirect('/admin');

    expect($staff->fresh()->getAppAuthenticationRecoveryCodes())->toBe([]);
});

test('stale MFA markers are cleared and sent back to the challenge on full requests', function () {
    $staff = staffPanelUser('support_agent');
    $staff->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();

    $this->actingAs($staff, 'web')->withSession([
        'staff_mfa_verified_user_id' => (string) $staff->getKey(),
        'staff_mfa_verified_secret_hash' => hash('sha256', (string) $staff->getAppAuthenticationSecret()),
        'staff_mfa_verified_at' => now()->subSeconds(901)->timestamp,
    ])->get('/admin')
        ->assertRedirect(route('staff.mfa.challenge'))
        ->assertSessionMissing('staff_mfa_verified_user_id')
        ->assertSessionMissing('staff_mfa_verified_at');
});

test('staff TOTP uses a one-step code window', function () {
    $panel = Filament::getPanel('admin');

    if (! $panel instanceof Panel) {
        throw new RuntimeException('The admin panel is not registered.');
    }

    $authentication = $panel->getMultiFactorAuthenticationProviders()['app'];

    expect($authentication)->toBeInstanceOf(AppAuthentication::class);

    if (! $authentication instanceof AppAuthentication) {
        throw new RuntimeException('The staff panel app authentication provider is not registered.');
    }

    expect($authentication->getCodeWindow())->toBe(1)
        ->and(app(AppAuthentication::class)->getCodeWindow())->toBe(1);
});

test('the admin panel registers staff MFA as persistent auth middleware', function () {
    $panel = Filament::getPanel('admin');

    if (! $panel instanceof Panel) {
        throw new RuntimeException('The admin panel is not registered.');
    }

    expect($panel->getAuthMiddleware())
        ->toContain(EnsureFreshStaffMfa::class)
        ->and(app(PersistentMiddleware::class)->getPersistentMiddleware())
        ->toContain(EnsureFreshStaffMfa::class);
});

test('directly invoked staff MFA middleware passes a fresh marker', function () {
    $staff = staffPanelUser('support_agent');
    $staff->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $panel = Filament::getPanel('admin');

    if (! $panel instanceof Panel) {
        throw new RuntimeException('The admin panel is not registered.');
    }

    Filament::setCurrentPanel($panel);
    $this->actingAs($staff, 'web')->withSession([
        'staff_mfa_verified_user_id' => (string) $staff->getKey(),
        'staff_mfa_verified_secret_hash' => hash('sha256', (string) $staff->getAppAuthenticationSecret()),
        'staff_mfa_verified_at' => now()->timestamp,
    ]);

    $request = Request::create('/admin/support-cases/1/workspace');
    $request->setLaravelSession(app('session.store'));
    $request->setUserResolver(fn (?string $guard = null): ?User => $guard === 'web' ? $staff : null);
    $nextCalled = false;
    $response = app(EnsureFreshStaffMfa::class)->handle(
        $request,
        function (Request $request) use (&$nextCalled): Response {
            $nextCalled = true;

            return new Response('passed');
        },
    );

    expect($nextCalled)->toBeTrue()
        ->and($response->getContent())->toBe('passed');
});

test('directly invoked staff MFA middleware redirects cleared or stale markers and clears them', function (string $markerState) {
    $staff = staffPanelUser('support_agent');
    $staff->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $panel = Filament::getPanel('admin');

    if (! $panel instanceof Panel) {
        throw new RuntimeException('The admin panel is not registered.');
    }

    Filament::setCurrentPanel($panel);

    $sessionData = $markerState === 'stale' ? [
        'staff_mfa_verified_user_id' => (string) $staff->getKey(),
        'staff_mfa_verified_secret_hash' => hash('sha256', (string) $staff->getAppAuthenticationSecret()),
        'staff_mfa_verified_at' => now()->subSeconds(901)->timestamp,
    ] : [];
    $this->actingAs($staff, 'web')->withSession($sessionData);

    $request = Request::create('/admin/support-cases/1/workspace');
    $request->setLaravelSession(app('session.store'));
    $request->setUserResolver(fn (?string $guard = null): ?User => $guard === 'web' ? $staff : null);
    $response = app(EnsureFreshStaffMfa::class)->handle(
        $request,
        fn (Request $request): Response => new Response('passed'),
    );

    expect($response->getStatusCode())->toBe(302)
        ->and($response->getTargetUrl())->toBe(route('staff.mfa.challenge'))
        ->and(app('session.store')->has('staff_mfa_verified_user_id'))->toBeFalse()
        ->and(app('session.store')->has('staff_mfa_verified_at'))->toBeFalse();
})->with([
    'cleared marker' => 'cleared',
    'stale marker' => 'stale',
]);

test('a stale MFA marker redirects from the workspace before an invite is revoked', function () {
    $staff = staffPanelUser('support_agent');
    $staff->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $lead = staffPanelUser('support_lead');
    $profile = FinancialProfile::factory()->create();
    $case = SupportCase::factory()->create([
        'profile_id' => $profile->getKey(),
        'opened_by' => $staff->getKey(),
    ]);
    $case->grants()->create([
        'requested_by' => $staff->getKey(),
        'approved_by' => $lead->getKey(),
        'status' => SupportAccessGrantStatus::Approved,
        'starts_at' => now()->subMinute(),
        'expires_at' => now()->addMinutes(30),
    ]);
    $invite = ProfileInvite::factory()->create([
        'profile_id' => $profile->getKey(),
        'invited_by' => $profile->owner_user_id,
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($staff, 'web')->withSession([
        'staff_mfa_verified_user_id' => (string) $staff->getKey(),
        'staff_mfa_verified_secret_hash' => hash('sha256', (string) $staff->getAppAuthenticationSecret()),
        'staff_mfa_verified_at' => now()->subSeconds(901)->timestamp,
    ])->get("/admin/support-cases/{$case->getKey()}/workspace")
        ->assertRedirect(route('staff.mfa.challenge'))
        ->assertSessionMissing('staff_mfa_verified_user_id')
        ->assertSessionMissing('staff_mfa_verified_at');

    expect($invite->fresh()->revoked_at)->toBeNull();
});

test('staff verification is invalidated when another session rotates the authenticator secret', function () {
    $staff = staffPanelUser('support_agent');
    $staff->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $staff->saveAppAuthenticationRecoveryCodes([Hash::make('rotation-recovery-code')]);

    $this->actingAs($staff, 'web')->post(route('staff.mfa.verify'), [
        'recovery_code' => 'rotation-recovery-code',
    ])->assertRedirect('/admin')
        ->assertSessionHas('staff_mfa_verified_secret_hash', hash('sha256', 'JBSWY3DPEHPK3PXP'));

    $this->get('/admin')->assertOk();
    $rotated = $staff->fresh();
    $rotated->forceFill(['app_authentication_secret' => 'KRUGS4ZANFZSAYJA'])->save();
    $this->actingAs($rotated, 'web')->get('/admin')
        ->assertRedirect(route('staff.mfa.challenge'))
        ->assertSessionMissing('staff_mfa_verified_user_id')
        ->assertSessionMissing('staff_mfa_verified_at')
        ->assertSessionMissing('staff_mfa_verified_secret_hash');

    $this->withSession([
        'staff_mfa_verified_user_id' => (string) $rotated->getKey(),
        'staff_mfa_verified_at' => now()->timestamp,
    ])->get('/admin')->assertRedirect(route('staff.mfa.challenge'));
});

test('staff MFA challenge cannot validate recovery codes after authenticator removal', function () {
    $staff = staffPanelUser('support_agent');
    $staff->saveAppAuthenticationRecoveryCodes([Hash::make('unused-recovery-code')]);

    $this->actingAs($staff, 'web')->post(route('staff.mfa.verify'), [
        'recovery_code' => 'unused-recovery-code',
    ])->assertRedirect('/admin/multi-factor-authentication/set-up')
        ->assertSessionMissing('staff_mfa_verified_user_id');
    expect($staff->fresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(1);
});

test('staff challenge is localized and never flashes submitted authentication credentials', function () {
    $staff = staffPanelUser('support_agent');
    $staff->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $staff->saveAppAuthenticationRecoveryCodes([Hash::make('unused-recovery-code')]);

    $this->actingAs($staff, 'web')->withSession(['locale' => 'ms'])
        ->get(route('staff.mfa.challenge'))
        ->assertOk()
        ->assertSee('Sahkan log masuk kakitangan anda')
        ->assertSee('Kod pemulihan');

    $this->from(route('staff.mfa.challenge'))->post(route('staff.mfa.verify'), [
        'code' => '123456',
        'recovery_code' => 'invalid-recovery-code',
    ])->assertRedirect(route('staff.mfa.challenge'))
        ->assertSessionHasErrors(['recovery_code' => 'Kod tidak sah atau telah digunakan.'])
        ->assertSessionMissing('_old_input.code')
        ->assertSessionMissing('_old_input.recovery_code')
        ->assertSessionMissing('staff_mfa_verified_user_id');

    $this->view('staff.mfa-challenge', ['errors' => session('errors')])
        ->assertSee('aria-describedby="recovery-code-error"', false)
        ->assertSee('Kod tidak sah atau telah digunakan.')
        ->assertDontSee('invalid-recovery-code');

    $this->from(route('staff.mfa.challenge'))->post(route('staff.mfa.verify'), [
        'code' => str_repeat('1', 129),
        'recovery_code' => 'unused-recovery-code',
    ])->assertSessionHasErrors('code')
        ->assertSessionMissing('_old_input.code')
        ->assertSessionMissing('_old_input.recovery_code');

    expect($staff->fresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(1);
});

test('a stale authenticated user cannot replay a consumed recovery code', function () {
    $staff = staffPanelUser('support_agent');
    $staff->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $staff->saveAppAuthenticationRecoveryCodes([Hash::make('single-use-code')]);
    $stale = $staff->fresh();

    $this->actingAs($staff, 'web')->post(route('staff.mfa.verify'), [
        'recovery_code' => 'single-use-code',
    ])->assertRedirect('/admin');

    $this->actingAs($stale, 'web')->withSession([
        'staff_mfa_verified_user_id' => null,
    ])->from(route('staff.mfa.challenge'))->post(route('staff.mfa.verify'), [
        'recovery_code' => 'single-use-code',
    ])->assertRedirect(route('staff.mfa.challenge'))
        ->assertSessionHasErrors('recovery_code');

    expect($staff->fresh()->getAppAuthenticationRecoveryCodes())->toBe([]);
});

test('staff authenticator secrets and recovery codes are hidden from model serialization', function () {
    $staff = staffPanelUser('support_agent');
    $staff->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $staff->saveAppAuthenticationRecoveryCodes([Hash::make('serialization-test-code')]);
    $fresh = $staff->fresh();

    expect($fresh->getAppAuthenticationSecret())->not->toBeNull()
        ->and($fresh->getAppAuthenticationRecoveryCodes())->toHaveCount(1)
        ->and($fresh->toArray())->not->toHaveKeys(['app_authentication_secret', 'app_authentication_recovery_codes']);
});

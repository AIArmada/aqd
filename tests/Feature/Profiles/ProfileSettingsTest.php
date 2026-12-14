<?php

use AIArmada\Addressing\Features\Geography\Api\AreaReferenceReader;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use App\Features\PromiseTracker\Actions\Data\CreateApiTokenData;
use App\Features\PromiseTracker\Actions\Data\UpdateFinancialProfileData;
use App\Features\PromiseTracker\Actions\Profiles\CreateApiToken;
use App\Features\PromiseTracker\Actions\Profiles\RevokeApiToken;
use App\Features\PromiseTracker\Actions\Profiles\UpdateFinancialProfile;
use App\Features\PromiseTracker\Domain\Enums\ApiTokenAbility;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\EntryPoints\Livewire\Profiles\Settings as ProfileSettings;
use App\Features\PromiseTracker\EntryPoints\Livewire\Profiles\Tokens as ProfileTokens;
use App\Features\PromiseTracker\Models\ApiToken;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('profile settings update the name, timezone, and interest-free preference', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $originalCurrency = $profile->base_currency;

    app(UpdateFinancialProfile::class)->handle($user, $profile, UpdateFinancialProfileData::fromInput([
        'name' => 'Household',
        'timezone' => 'UTC',
        'countryCode' => 'SG',
        'interestFreeMode' => false,
    ]));

    expect($profile->fresh()->name)->toBe('Household')
        ->and($profile->fresh()->timezone)->toBe('UTC')
        ->and($profile->fresh()->country_code)->toBe('SG')
        ->and($profile->fresh()->interest_free_mode)->toBeFalse()
        ->and($profile->fresh()->base_currency)->toBe($originalCurrency);
});

test('omitting optional profile preferences preserves their saved values', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $profile->forceFill(['interest_free_mode' => false, 'show_hijri' => true])->save();

    app(UpdateFinancialProfile::class)->handle($user, $profile, UpdateFinancialProfileData::fromInput([
        'name' => 'Renamed without preference changes',
        'timezone' => 'UTC',
    ]));

    expect($profile->fresh()->interest_free_mode)->toBeFalse()
        ->and($profile->fresh()->show_hijri)->toBeTrue();
});

test('viewers cannot open profile settings', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);

    $this->actingAs($viewer)
        ->get(route('profile-settings.edit', $profile))
        ->assertForbidden();
});

test('the profile switcher lists accessible profiles and changes only the route profile', function () {
    $user = User::factory()->create();
    $firstProfile = $user->financialProfiles()->firstOrFail();
    $secondProfile = $user->financialProfiles()->create([
        'name' => 'Travel',
        'base_currency' => 'USD',
        'timezone' => 'UTC',
        'is_archived' => false,
    ]);

    $response = $this->actingAs($user)->get(route('promises.index', $firstProfile));

    $response->assertOk()
        ->assertSee($firstProfile->name)
        ->assertSee($secondProfile->name)
        ->assertSee(route('today.index', ['profile' => $secondProfile]));
});

test('profile settings save through the owner-only livewire component', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $this->actingAs($user);

    Livewire::test(ProfileSettings::class, ['profile' => $profile])
        ->set('name', 'Renamed profile')
        ->set('timezone', 'Europe/London')
        ->set('countryCode', 'GB')
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('financial_profiles', [
        'id' => $profile->getKey(),
        'name' => 'Renamed profile',
        'timezone' => 'Europe/London',
        'country_code' => 'GB',
        'base_currency' => 'MYR',
    ]);
});

test('token management shows a secret once and revoking it invalidates the token', function () {
    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $this->actingAs($user);

    $component = Livewire::test(ProfileTokens::class, ['profile' => $profile])
        ->set('name', 'Read integration')
        ->set('abilities', [ApiTokenAbility::Read->value])
        ->call('createToken')
        ->assertHasNoErrors();
    $plainToken = $component->get('latestPlainToken');
    $token = ApiToken::query()->where('profile_id', $profile->getKey())->firstOrFail();

    expect($plainToken)->toBeString()
        ->and($token->abilities)->toBe([ApiTokenAbility::Read->value]);

    $this->get(route('profile-tokens.index', $profile))->assertOk()->assertDontSee($plainToken);
    $component->call('revoke', $token->getKey())->assertHasNoErrors();
    $this->assertDatabaseMissing('api_tokens', ['id' => $token->getKey()]);
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/v1/promises')
        ->assertUnauthorized();
});

test('tokens cannot be revoked through another profile', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $otherProfile = $otherUser->financialProfiles()->firstOrFail();
    $token = app(CreateApiToken::class)->handle(
        $user,
        $profile,
        CreateApiTokenData::fromInput(['name' => 'Private']),
    );

    expect(fn () => app(RevokeApiToken::class)->handle($user, $otherProfile, $token))
        ->toThrow(AuthorizationException::class);
});

test('new profile market defaults are deployment configuration and not inferred from language', function () {
    config([
        'ipromise.defaults.country' => 'JP',
        'ipromise.defaults.currency' => 'JPY',
        'ipromise.defaults.timezone' => 'Asia/Tokyo',
    ]);

    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();

    expect($profile->country_code)->toBe('JP')
        ->and($profile->base_currency)->toBe('JPY')
        ->and($profile->timezone)->toBe('Asia/Tokyo');

    Livewire::actingAs($user)->test(ProfileSettings::class, ['profile' => $profile])
        ->set('countryCode', 'ZZ')
        ->call('save')
        ->assertHasErrors(['countryCode']);

    expect($profile->fresh()->country_code)->toBe('JP');
});

test('regional settings are bilingual and state the limits of regional capabilities', function () {
    $user = User::factory()->create(['locale' => 'ms']);
    $profile = $user->financialProfiles()->firstOrFail();
    app()->setLocale('ms');

    Livewire::actingAs($user)->test(ProfileSettings::class, ['profile' => $profile])
        ->assertSee(__('app.profile_settings_title'))
        ->assertSee(__('app.profile_market_availability'))
        ->set('countryCode', 'GB')
        ->set('timezone', 'Europe/London')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee(__('app.profile_settings_saved'));

    expect($profile->refresh()->country_code)->toBe('GB')
        ->and($profile->timezone)->toBe('Europe/London')
        ->and($profile->base_currency)->toBe('MYR')
        ->and($user->refresh()->locale)->toBe('ms');
});

test('profile country preferences use the seeded addressing catalogue without coupling market settings', function () {
    $countries = app(AreaReferenceReader::class);
    $malaysia = AddressCountry::query()->where('iso2', 'MY')->sole();
    expect($countries->countryCodes())->toHaveCount(249)
        ->toContain('MY', 'SG', 'XK')
        ->not->toContain('IL', 'ZZ')
        ->and($malaysia->phone_code)->toBe('60')
        ->and($malaysia->currencies()->where('code', 'MYR')->exists())->toBeTrue()
        ->and($malaysia->timezones()->where('name', 'Asia/Kuala_Lumpur')->exists())->toBeTrue();

    $user = User::factory()->create();
    $profile = $user->financialProfiles()->firstOrFail();
    $component = Livewire::actingAs($user)->test(ProfileSettings::class, ['profile' => $profile]);
    $component->set('countryCode', 'XK')->call('save')->assertHasNoErrors();
    expect($profile->refresh()->country_code)->toBe('XK')
        ->and($profile->base_currency)->toBe('MYR')
        ->and($profile->timezone)->toBe('Asia/Kuala_Lumpur');

    $component->set('countryCode', 'IL')->call('save')->assertHasErrors(['countryCode']);
    expect($profile->refresh()->country_code)->toBe('XK');
    $component->set('countryCode', '')->call('save')->assertHasNoErrors();
    expect($profile->refresh()->country_code)->toBeNull();
});

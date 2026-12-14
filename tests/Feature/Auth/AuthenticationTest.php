<?php

use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;

pest()->use(RefreshDatabase::class);

test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home', absolute: false));

    $this->assertAuthenticated();
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertSessionHasErrorsIn('email');

    $this->assertGuest();
});

test('users with two factor enabled are redirected to two factor challenge', function () {
    $this->requireFortifyFeature(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'));

    $this->assertGuest();
});

test('Malay authentication screens and native validation errors use the selected language', function () {
    $this->from(route('login'))->get(route('locale.switch', ['locale' => 'ms']))->assertRedirect(route('login'));
    $this->get(route('login'))->assertOk()
        ->assertSee('Log masuk ke akaun anda')
        ->assertSee('Alamat e-mel')
        ->assertDontSee('Log in to your account');
    $this->get(route('register'))->assertOk()->assertSee('Cipta akaun');
    $this->post(route('login.store'), ['email' => 'missing@example.test', 'password' => 'invalid'])
        ->assertSessionHasErrors(['email' => 'Maklumat log masuk tidak sepadan dengan rekod kami.']);
    $this->post(route('register.store'), [
        'name' => '',
        'email' => 'invalid',
        'password' => 'password',
        'password_confirmation' => 'different',
    ])->assertSessionHasErrors([
        'name' => 'Nama wajib diisi.',
        'email' => 'Alamat e-mel mesti alamat e-mel yang sah.',
        'password' => 'Pengesahan Kata laluan tidak sepadan.',
    ]);
});

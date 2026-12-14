<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Auth;

use App\Features\PromiseTracker\Actions\Auth\CreateNewUser;
use App\Features\PromiseTracker\Actions\Auth\ResetUserPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    private function configureViews(): void
    {
        Fortify::loginView(fn (): View => view('pages::auth.login'));
        Fortify::verifyEmailView(fn (): View => view('pages::auth.verify-email'));
        Fortify::twoFactorChallengeView(fn (): View => view('pages::auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn (): View => view('pages::auth.confirm-password'));
        Fortify::registerView(fn (): View => view('pages::auth.register'));
        Fortify::resetPasswordView(fn (): View => view('pages::auth.reset-password'));
        Fortify::requestPasswordResetLinkView(fn (): View => view('pages::auth.forgot-password'));
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', fn (Request $request): Limit => Limit::perMinute(5)->by($request->session()->get('login.id')));

        RateLimiter::for('login', function (Request $request): Limit {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request): Limit {
            $credentialId = $request->input('credential.id');

            return Limit::perMinute(10)->by(
                ($credentialId ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}

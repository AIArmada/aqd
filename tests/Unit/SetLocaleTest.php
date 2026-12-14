<?php

namespace Tests\Unit;

use App\Platform\Http\Middleware\SetLocale;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SetLocaleTest extends TestCase
{
    public function test_it_uses_the_authenticated_user_locale_without_a_session_store(): void
    {
        config(['app.locale' => 'en']);
        $request = Request::create('/admin');
        $request->setUserResolver(fn (?string $guard = null): object => (object) ['locale' => 'ms']);

        self::assertFalse($request->hasSession());

        $response = app(SetLocale::class)->handle(
            $request,
            fn (Request $request): Response => response()->noContent(),
        );

        self::assertSame('ms', app()->getLocale());
        self::assertSame(204, $response->getStatusCode());
    }

    public function test_it_uses_the_configured_locale_without_a_session_or_user(): void
    {
        config(['app.locale' => 'ms']);
        $request = Request::create('/admin');

        self::assertFalse($request->hasSession());

        $response = app(SetLocale::class)->handle(
            $request,
            fn (Request $request): Response => response()->noContent(),
        );

        self::assertSame('ms', app()->getLocale());
        self::assertSame(204, $response->getStatusCode());
    }

    public function test_it_prefers_supported_session_locale_and_ignores_an_invalid_session_locale(): void
    {
        config(['app.locale' => 'en']);
        $request = Request::create('/');
        $request->setUserResolver(fn (?string $guard = null): object => (object) ['locale' => 'ms']);
        $session = new Store('locale-test', new ArraySessionHandler(120));
        $request->setLaravelSession($session);

        $session->put('locale', 'en');
        app(SetLocale::class)->handle($request, fn (Request $request): Response => response()->noContent());
        self::assertSame('en', app()->getLocale());

        $session->put('locale', 'invalid');
        app(SetLocale::class)->handle($request, fn (Request $request): Response => response()->noContent());
        self::assertSame('ms', app()->getLocale());
    }

    public function test_it_falls_back_to_configured_supported_language_then_english(): void
    {
        $request = Request::create('/');
        $request->setUserResolver(fn (?string $guard = null): object => (object) ['locale' => 'invalid']);
        config(['app.locale' => 'invalid', 'app.fallback_locale' => 'ms']);

        app(SetLocale::class)->handle($request, fn (Request $request): Response => response()->noContent());
        self::assertSame('ms', app()->getLocale());

        config(['app.locale' => 'invalid', 'app.fallback_locale' => 'invalid']);
        app(SetLocale::class)->handle($request, fn (Request $request): Response => response()->noContent());
        self::assertSame('en', app()->getLocale());
    }
}

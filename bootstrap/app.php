<?php

declare(strict_types=1);

use App\Features\PromiseTracker\Domain\Money\MoneyRangeException;
use App\Platform\Http\Middleware\DisableAuthzImpersonationRoutes;
use App\Platform\Http\Middleware\SecurityHeaders;
use App\Platform\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->preventRequestForgery(except: ['webhooks/payments/*']);
        $middleware->append(SecurityHeaders::class);
        $middleware->prepend(DisableAuthzImpersonationRoutes::class);
        $middleware->web(append: [SetLocale::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->map(MoneyRangeException::class, fn (MoneyRangeException $exception): HttpException => new HttpException(422, __('promises.money_range_exceeded'), $exception));
        $exceptions->render(function (InvalidSignatureException $exception, Request $request): ?Response {
            if ($request->routeIs('attachments.download', 'profile.exports.download')) {
                return response()->make('Not Found', 404);
            }

            return null;
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

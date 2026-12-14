<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Middleware;

use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\StaffMfaSession;
use Closure;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFreshStaffMfa
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        $panel = Filament::getCurrentOrDefaultPanel();

        abort_unless($user instanceof User && $panel instanceof Panel && $user->canAccessPanel($panel), 403);

        if (blank($user->getAppAuthenticationSecret())) {
            StaffMfaSession::clear($request->session());
            if ($request->is('admin/multi-factor-authentication/*')) {
                return $next($request);
            }

            return redirect()->to(Filament::getSetUpRequiredMultiFactorAuthenticationUrl() ?? '/admin/multi-factor-authentication/set-up');
        }

        if (StaffMfaSession::isFresh($user, $request->session())) {
            return $next($request);
        }

        StaffMfaSession::clear($request->session());

        if ($request->is('admin/*')) {
            $request->session()->put('staff_mfa_intended', $request->getRequestUri());
        }

        return redirect()->route('staff.mfa.challenge');
    }
}

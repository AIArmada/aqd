<?php

declare(strict_types=1);

namespace App\Features\Aqd\EntryPoints\Filament\Auth;

use App\Features\Aqd\Models\User;
use App\Features\Aqd\Services\StaffMfaSession;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;

class StaffLogin extends Login
{
    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();

        if ($response !== null) {
            $user = Filament::auth()->user();

            if ($user instanceof User) {
                StaffMfaSession::mark($user, request()->session());
            }
        }

        return $response;
    }
}

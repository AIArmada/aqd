<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Profiles;

use App\Features\Aqd\Actions\Data\UpdateUserLocaleData;
use App\Features\Aqd\Models\User;
use Illuminate\Support\Facades\Session;

final readonly class UpdateUserLocale
{
    public function handle(User $user, UpdateUserLocaleData $data): User
    {
        $user->forceFill(['locale' => $data->locale])->save();
        Session::put('locale', $data->locale);

        return $user->refresh();
    }
}

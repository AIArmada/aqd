<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Profiles;

use App\Features\PromiseTracker\Concerns\ProfileValidationRules;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final readonly class UpdateUserProfile
{
    use ProfileValidationRules;

    /** @param array<string, mixed> $input */
    public function handle(User $user, array $input): User
    {
        return DB::transaction(function () use ($user, $input): User {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $validated = Validator::make($input, $this->profileRules($locked->getKey()))->validate();
            $locked->fill($validated);

            if ($locked->isDirty('email')) {
                $locked->email_verified_at = null;
            }

            $locked->save();

            return $locked->refresh();
        });
    }
}

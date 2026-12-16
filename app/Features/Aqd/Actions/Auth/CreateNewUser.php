<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Auth;

use App\Features\Aqd\Concerns\PasswordValidationRules;
use App\Features\Aqd\Concerns\ProfileValidationRules;
use App\Features\Aqd\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;

final readonly class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(fn (): User => User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]));
    }
}

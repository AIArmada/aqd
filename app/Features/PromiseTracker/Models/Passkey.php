<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Laravel\Passkeys\Passkey as BasePasskey;

final class Passkey extends BasePasskey
{
    #[\Override]
    protected $table = 'passkeys';

    #[\Override]
    protected $hidden = ['credential', 'credential_id'];

    use HasUuids;
}

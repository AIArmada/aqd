<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Obligations;

use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\User;

final readonly class DisputeObligation
{
    public function __construct(private readonly ChangeObligationStatus $changeStatus) {}

    public function handle(User $user, Obligation $obligation): Obligation
    {
        return $this->changeStatus->handle($user, $obligation, 'dispute');
    }
}

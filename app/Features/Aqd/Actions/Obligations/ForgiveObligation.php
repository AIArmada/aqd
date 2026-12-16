<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Obligations;

use App\Features\Aqd\Actions\Data\ReduceObligationData;
use App\Features\Aqd\Domain\Enums\MoneyEntry;
use App\Features\Aqd\Models\MoneyMovement;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\User;
use Illuminate\Database\Eloquent\Collection;

final readonly class ForgiveObligation
{
    public function __construct(private readonly ReduceObligationBalance $reduceBalance) {}

    /** @return Collection<int, MoneyMovement> */
    public function handle(User $user, Obligation $obligation, ReduceObligationData $data, ?string $submissionKey = null): Collection
    {
        return $this->reduceBalance->handle($user, $obligation, $data, MoneyEntry::Forgiveness, $submissionKey);
    }
}

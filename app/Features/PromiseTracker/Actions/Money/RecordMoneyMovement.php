<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Money;

use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ConfirmedMovementWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class RecordMoneyMovement
{
    public function __construct(private ConfirmedMovementWriter $writer) {}

    public function handle(User $user, Obligation $obligation, RecordMovementData $data): MoneyMovement
    {
        $obligation->loadMissing('record.profile');
        Gate::forUser($user)->authorize('recordMovement', $obligation);

        return DB::transaction(fn (): MoneyMovement => $this->writer->handle($user, $obligation, $data));
    }
}

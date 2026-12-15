<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\SettleObligationData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use App\Features\PromiseTracker\Persistence\SubmissionKeys;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class SettleObligation
{
    public function __construct(
        private readonly OutstandingBalance $outstandingBalance,
        private readonly RecordMoneyMovement $recordMoneyMovement,
        private readonly RecordWriteLock $writeLock,
        private readonly SubmissionKeys $submissions,
    ) {}

    /** @return Collection<int, MoneyMovement> */
    public function handle(User $user, Obligation $obligation, SettleObligationData $data, ?string $submissionKey = null): Collection
    {
        Gate::forUser($user)->authorize('recordMovement', $obligation);

        try {
            return DB::transaction(function () use ($user, $obligation, $data, $submissionKey): Collection {
                $lockedObligation = $this->writeLock->obligation($obligation);
                $lockedObligation->loadMissing('record.profile');
                Gate::forUser($user)->authorize('recordMovement', $lockedObligation);

                return $this->submissions->run(
                    $user,
                    $lockedObligation->record->profile,
                    'obligation.settle',
                    $submissionKey,
                    [
                        'obligation_id' => (string) $lockedObligation->getKey(),
                        'note' => $data->note,
                    ],
                    function () use ($user, $lockedObligation, $data): Collection {
                        $this->outstandingBalance->forget($lockedObligation);
                        $balances = $this->outstandingBalance->forObligation($lockedObligation);
                        $movements = new Collection;
                        $date = today($lockedObligation->record->profile->timezone)->toDateString();

                        foreach ($balances as $currency => $balance) {
                            if ($balance === 0) {
                                continue;
                            }

                            $movements->push($this->recordMoneyMovement->handle(
                                $user,
                                $lockedObligation,
                                RecordMovementData::settlement(abs($balance), $currency, $date, $data->note),
                            ));
                        }

                        return $movements;
                    },
                    /** @param Collection<int, MoneyMovement> $movements */
                    fn (Collection $movements): array => [
                        'movement_ids' => $movements->map(fn (MoneyMovement $movement): string => (string) $movement->getKey())->values()->all(),
                    ],
                    /** @param array{movement_ids: list<string>} $stored */
                    function (array $stored) use ($user, $lockedObligation): Collection {
                        $fresh = Obligation::query()->whereKey($lockedObligation->getKey())->with('record.profile')->firstOrFail();
                        Gate::forUser($user)->authorize('recordMovement', $fresh);

                        return new Collection(array_map(
                            fn (string $id): MoneyMovement => MoneyMovement::query()->where('obligation_id', $fresh->getKey())->whereKey($id)->firstOrFail(),
                            $stored['movement_ids'],
                        ));
                    },
                );
            });
        } finally {
            $this->outstandingBalance->forget($obligation);
        }
    }
}

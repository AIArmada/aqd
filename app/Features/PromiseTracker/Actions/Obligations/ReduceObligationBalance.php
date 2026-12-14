<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\ReduceObligationData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use App\Features\PromiseTracker\Persistence\SubmissionKeys;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class ReduceObligationBalance
{
    public function __construct(
        private readonly OutstandingBalance $outstandingBalance,
        private readonly RecordMoneyMovement $recordMoneyMovement,
        private readonly RecordWriteLock $writeLock,
        private readonly SubmissionKeys $submissions,
    ) {}

    /** @return Collection<int, MoneyMovement> */
    public function handle(User $user, Obligation $obligation, ReduceObligationData $data, MoneyEntry $entry, ?string $submissionKey = null): Collection
    {
        $obligation->loadMissing('record.profile', 'moneySubject');
        Gate::forUser($user)->authorize('recordMovement', $obligation);

        return DB::transaction(function () use ($user, $obligation, $data, $entry, $submissionKey): Collection {
            $locked = $this->writeLock->obligation($obligation);
            $locked->loadMissing('record.profile', 'moneySubject');
            Gate::forUser($user)->authorize('recordMovement', $locked);

            return $this->submissions->run(
                $user,
                $locked->record->profile,
                'money.reduce',
                $submissionKey,
                [
                    'obligation_id' => (string) $locked->getKey(),
                    'entry' => $entry->value,
                    'amount_minor' => $data->amountMinor,
                    'currency' => $data->currency,
                    'note' => $data->note,
                ],
                function () use ($user, $locked, $data, $entry): Collection {
                    if ($locked->subject_type !== SubjectType::Money) {
                        throw ValidationException::withMessages(['obligation' => 'Only money promises can be forgiven or written off.']);
                    }

                    $balances = $this->outstandingBalance->forObligation($locked);
                    $targets = $data->amountMinor === null
                        ? array_filter($balances, static fn (int $balance): bool => $balance !== 0)
                        : [$data->currency => $balances[$data->currency] ?? 0];

                    if ($targets === []) {
                        throw ValidationException::withMessages(['amount' => 'This promise has no outstanding balance to reduce.']);
                    }

                    $movements = new Collection;
                    foreach ($targets as $currency => $balance) {
                        $amountMinor = $data->amountMinor ?? abs($balance);
                        if ($balance === 0 || $amountMinor > abs($balance)) {
                            throw ValidationException::withMessages(['amount' => 'The amount cannot exceed the outstanding balance in that currency.']);
                        }

                        $movements->push($this->recordMoneyMovement->handle($user, $locked, RecordMovementData::confirmed(
                            $amountMinor,
                            (string) $currency,
                            $entry,
                            today($locked->record->profile->timezone)->toDateString(),
                            $data->note,
                            ['signed_effect' => $entry->signedEffectForBalance($locked->direction, $balance)],
                            $entry === MoneyEntry::Forgiveness ? 'obligation_forgiven' : 'obligation_written_off',
                        )));
                    }

                    return $movements;
                },
                /** @param Collection<int, MoneyMovement> $movements */
                fn (Collection $movements): array => [
                    'movement_ids' => $movements->map(fn (MoneyMovement $movement): string => (string) $movement->getKey())->values()->all(),
                ],
                /** @param array{movement_ids: list<string>} $stored */
                function (array $stored) use ($user, $locked): Collection {
                    $fresh = Obligation::query()->whereKey($locked->getKey())->with('record.profile')->firstOrFail();
                    Gate::forUser($user)->authorize('recordMovement', $fresh);

                    return new Collection(array_map(
                        fn (string $id): MoneyMovement => MoneyMovement::query()->where('obligation_id', $fresh->getKey())->whereKey($id)->firstOrFail(),
                        $stored['movement_ids'],
                    ));
                },
            );
        });
    }
}

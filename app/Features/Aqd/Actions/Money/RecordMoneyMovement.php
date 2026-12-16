<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Money;

use App\Features\Aqd\Actions\Data\RecordMovementData;
use App\Features\Aqd\Models\MoneyMovement;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ConfirmedMovementWriter;
use App\Features\Aqd\Persistence\SubmissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class RecordMoneyMovement
{
    public function __construct(private ConfirmedMovementWriter $writer, private SubmissionKeys $submissions) {}

    public function handle(User $user, Obligation $obligation, RecordMovementData $data, ?string $submissionKey = null): MoneyMovement
    {
        $obligation->loadMissing('record.profile');
        Gate::forUser($user)->authorize('recordMovement', $obligation);

        return DB::transaction(fn (): MoneyMovement => $this->submissions->run(
            $user,
            $obligation->record->profile,
            'money.movement',
            $submissionKey,
            [
                'obligation_id' => (string) $obligation->getKey(),
                'amount_minor' => $data->amountMinor,
                'currency' => $data->currency,
                'entry' => $data->entry?->value,
                'occurred_on' => $data->occurredOn,
                'note' => $data->note,
                'allow_overpayment' => $data->allowOverpayment,
                'attributed_party_id' => $data->attributedPartyId,
                'calculation' => $data->calculation,
                'source_reference' => $data->sourceReference,
            ],
            fn (): MoneyMovement => $this->writer->handle($user, $obligation, $data),
            fn (MoneyMovement $movement): array => ['movement_id' => (string) $movement->getKey()],
            function (array $stored) use ($user, $obligation): MoneyMovement {
                $fresh = Obligation::query()->whereKey($obligation->getKey())->with('record.profile')->firstOrFail();
                Gate::forUser($user)->authorize('recordMovement', $fresh);

                return MoneyMovement::query()->where('obligation_id', $fresh->getKey())->whereKey($stored['movement_id'])->firstOrFail();
            },
        ));
    }
}

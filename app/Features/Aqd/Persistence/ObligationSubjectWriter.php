<?php

declare(strict_types=1);

namespace App\Features\Aqd\Persistence;

use App\Features\Aqd\Actions\Data\ObligationSubjectData;
use App\Features\Aqd\Actions\Data\RecordMovementData;
use App\Features\Aqd\Actions\Money\RecordMoneyMovement;
use App\Features\Aqd\Domain\Enums\SubjectType;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\User;

final readonly class ObligationSubjectWriter
{
    public function __construct(private RecordMoneyMovement $recordMoneyMovement) {}

    public function handle(User $user, Obligation $obligation, ObligationSubjectData $data, ?string $note = null): void
    {
        match ($data->type) {
            SubjectType::Money => $this->createMoneySubject($user, $obligation, $data, $note),
            SubjectType::Quantity => $obligation->quantitySubject()->create([
                'name' => $data->quantityName,
                'total' => $data->quantityTotal,
                'unit' => $data->quantityUnit,
                'is_fractionable' => $data->isFractionable,
            ]),
            SubjectType::Commitment => $obligation->commitmentSubject()->create([
                'done_criteria' => $data->doneCriteria,
            ]),
        };
    }

    private function createMoneySubject(User $user, Obligation $obligation, ObligationSubjectData $data, ?string $note): void
    {
        $obligation->moneySubject()->create(['currency' => $data->currency]);
        $this->recordMoneyMovement->handle(
            $user,
            $obligation,
            RecordMovementData::opening($data->amountMinor, $data->currency, today($obligation->record->profile->timezone)->toDateString(), $note),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\Record;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class PromiseShowData
{
    /** @return EloquentCollection<int, Obligation> */
    public function obligations(Record $record): EloquentCollection
    {
        return $record->obligations()
            ->with(['moneySubject', 'chargeTerms', 'quantitySubject', 'commitmentSubject', 'shares.party', 'moneyMovements.recorder', 'moneyMovements.attachments', 'quantityReturns.recorder', 'quantityReturns.attachments', 'reminders'])
            ->get();
    }

    /** @return array<string, string> */
    public function prefill(Record $record, string $obligationId): array
    {
        $obligation = $record->obligations()
            ->with(['quantitySubject', 'commitmentSubject', 'moneySubject'])
            ->whereKey($obligationId)
            ->firstOrFail();
        $primaryParty = $record->partyLinks()
            ->where('role', PartyRole::Counterparty->value)
            ->where('is_primary', true)
            ->with('party')
            ->first()?->party;
        $prefill = [
            'partyName' => $primaryParty->display_name ?? '',
            'visibility' => $record->visibility->value,
            'purpose' => $record->title,
            'direction' => $obligation->direction->value,
            'subjectType' => $obligation->subject_type->value,
            'dueOn' => $obligation->due_on?->toDateString() ?? '',
            'note' => (string) ($record->note ?? ''),
        ];
        if ($primaryParty !== null) {
            $prefill['partyId'] = $primaryParty->getKey();
        }

        if ($obligation->moneySubject !== null) {
            $prefill['amount'] = '';
            $prefill['currency'] = $obligation->moneySubject->currency;
        }

        if ($obligation->quantitySubject !== null) {
            $prefill += [
                'quantityName' => $obligation->quantitySubject->name,
                'quantityTotal' => (string) $obligation->quantitySubject->total,
                'quantityUnit' => $obligation->quantitySubject->unit,
                'isFractionable' => $obligation->quantitySubject->is_fractionable ? '1' : '0',
            ];
        }

        if ($obligation->commitmentSubject !== null) {
            $prefill['doneCriteria'] = $obligation->commitmentSubject->done_criteria;
        }

        return $prefill;
    }

    public function evidenceParent(Record $record, string $obligationId, ?string $movementId, ?string $returnId): Model
    {
        abort_unless($movementId === null || $returnId === null, 404);
        if ($movementId !== null) {
            abort_unless(Str::isUuid($movementId), 404);

            return MoneyMovement::query()
                ->whereKey($movementId)
                ->whereIn('obligation_id', $record->obligations()->whereKey($obligationId)->select('obligations.id'))
                ->firstOrFail();
        }

        if ($returnId !== null) {
            abort_unless(Str::isUuid($returnId), 404);

            return QuantityReturn::query()
                ->whereKey($returnId)
                ->whereIn('obligation_id', $record->obligations()->whereKey($obligationId)->select('obligations.id'))
                ->firstOrFail();
        }

        return $record;
    }

    /**
     * @param  array<string, int>  $balances
     * @return array<int, array{currency: string, amount: int, direction: Direction|null, label: string}>
     */
    public function positions(Obligation $obligation, array $balances): array
    {
        return collect($balances)
            ->map(function (int $balance, string $currency) use ($obligation): array {
                $direction = $obligation->direction->forBalance($balance);

                return [
                    'currency' => $currency,
                    'amount' => abs($balance),
                    'direction' => $balance === 0 ? null : $direction,
                    'label' => $balance === 0 ? __('promises.statuses.settled') : __('promises.directions.'.$direction->value),
                ];
            })
            ->values()
            ->all();
    }
}

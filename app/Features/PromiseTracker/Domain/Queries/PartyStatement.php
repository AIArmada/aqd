<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Actions\Exports\ReadSnapshot;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\Gate;

final readonly class PartyStatement
{
    public function __construct(
        private RecordVisibilityQuery $visibility,
        private PartyExposure $exposure,
    ) {}

    /** @param resource $handle */
    public function write(Party $party, User $viewer, $handle): void
    {
        $recordIds = app(ReadSnapshot::class)->run(function () use ($party, $viewer, $handle): array {
            $current = Party::query()->whereKey($party->getKey())->firstOrFail();

            return $this->writeSnapshot($current, $viewer, $handle);
        });

        $current = Party::query()->whereKey($party->getKey())->firstOrFail();
        Gate::forUser($viewer)->authorize('view', $current);
        abort_unless($this->visibility->withinIds($this->visibility->forParty($current, $viewer), $recordIds)->count() === count($recordIds), 404);
    }

    /**
     * @param  resource  $handle
     * @return list<string>
     */
    private function writeSnapshot(Party $party, User $viewer, $handle): array
    {
        Gate::forUser($viewer)->authorize('view', $party);
        $records = $this->visibility->forParty($party, $viewer);
        $recordIds = array_values((clone $records)->pluck('records.id')->map(static fn (mixed $id): string => (string) $id)->all());
        $records = $this->visibility->withinIds($records, $recordIds);
        $obligations = Obligation::query()->whereIn('record_id', (clone $records)->select('records.id'));
        CsvRowWriter::write($handle, ['section', 'id', 'record_id', 'obligation_id', 'label', 'direction', 'status', 'currency', 'amount_minor', 'date', 'quantity', 'unit', 'amount_scope'], ProfileExport::MAX_SYNC_BYTES);
        CsvRowWriter::write($handle, ['statement', $party->getKey(), '', '', $party->display_name, '', '', '', '', now()->toIso8601String(), '', '', 'linked_records'], ProfileExport::MAX_SYNC_BYTES);
        $exposure = $this->exposure->forParty($party, $viewer, $recordIds);
        foreach (['to_pay', 'to_receive', 'inactive'] as $bucket) {
            foreach ($exposure[$bucket] as $currency => $amount) {
                CsvRowWriter::write($handle, ['current_balance', '', '', '', $bucket, '', '', $currency, $amount, '', '', '', 'party_share_non_archived'], ProfileExport::MAX_SYNC_BYTES);
            }
        }

        foreach ((clone $records)->lazyById(200, 'records.id', 'id') as $record) {
            CsvRowWriter::write($handle, ['record', $record->getKey(), '', '', $record->title, '', $record->is_archived ? 'archived' : 'active', '', '', $record->created_at?->toDateString(), '', '', 'linked_record'], ProfileExport::MAX_SYNC_BYTES);
        }
        foreach ((clone $obligations)->lazyById(200) as $obligation) {
            CsvRowWriter::write($handle, ['obligation', $obligation->getKey(), $obligation->record_id, '', $obligation->title, $obligation->direction->value, $obligation->status->value, '', '', $obligation->due_on?->toDateString(), '', '', 'whole_obligation'], ProfileExport::MAX_SYNC_BYTES);
        }

        $obligationIds = (clone $obligations)->select('obligations.id');
        foreach (MoneyMovement::query()->whereIn('obligation_id', clone $obligationIds)->whereIn('status', [MovementStatus::Confirmed->value, MovementStatus::Voided->value])->with('obligation')->lazyById(200) as $movement) {
            CsvRowWriter::write($handle, ['movement', $movement->getKey(), $movement->obligation->record_id, $movement->obligation_id, $movement->entry->value, $movement->obligation->direction->value, $movement->status->value, $movement->currency, $movement->amount_minor, $movement->occurred_on->toDateString(), '', '', 'whole_obligation'], ProfileExport::MAX_SYNC_BYTES);
        }
        foreach (QuantityReturn::query()->whereIn('obligation_id', clone $obligationIds)->with(['obligation.quantitySubject'])->lazyById(200) as $return) {
            CsvRowWriter::write($handle, ['return', $return->getKey(), $return->obligation->record_id, $return->obligation_id, '', $return->obligation->direction->value, $return->status->value, '', '', $return->occurred_on->toDateString(), $return->quantity, $return->obligation->quantitySubject?->unit, 'whole_obligation'], ProfileExport::MAX_SYNC_BYTES);
        }

        return $recordIds;
    }
}

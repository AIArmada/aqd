<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;

final readonly class PaymentReconciliation
{
    public function __construct(private RecordVisibilityQuery $visibility) {}

    /** @return array<string, mixed> */
    public function forProfile(FinancialProfile $profile, User $viewer): array
    {
        $recordIds = $this->visibility->forProfile($profile, $viewer)->select('records.id');
        $obligationIds = Obligation::query()->whereIn('record_id', clone $recordIds)->select('obligations.id');

        $awaiting = MoneyMovement::query()
            ->whereIn('obligation_id', clone $obligationIds)
            ->where('status', MovementStatus::Proposed->value)
            ->where('verification_level', VerificationLevel::Reported->value)
            ->with('obligation')
            ->latest('occurred_on')
            ->limit(50)
            ->get()
            ->map(static fn (MoneyMovement $movement): array => [
                'id' => $movement->getKey(),
                'obligation_title' => $movement->obligation->title,
                'amount_minor' => $movement->amount_minor,
                'currency' => $movement->currency,
                'occurred_on' => $movement->occurred_on->format('d M Y'),
                'entry' => $movement->entry->value,
                'source_reference' => $movement->source_reference,
                'reported_by_name' => is_string($movement->calculation['reported_by_name'] ?? null) ? $movement->calculation['reported_by_name'] : null,
            ])->values()->all();

        $duplicateGroups = MoneyMovement::query()
            ->whereIn('obligation_id', clone $obligationIds)
            ->whereNotNull('source_reference')
            ->where('status', '!=', MovementStatus::Voided->value)
            ->selectRaw('source_reference, currency, amount_minor, occurred_on, count(*) as aggregate_count')
            ->groupBy('source_reference', 'currency', 'amount_minor', 'occurred_on')
            ->havingRaw('count(*) > 1')
            ->limit(50)
            ->get();

        $duplicateReferences = [];
        foreach ($duplicateGroups as $group) {
            $legs = MoneyMovement::query()
                ->whereIn('obligation_id', clone $obligationIds)
                ->where('source_reference', $group->source_reference)
                ->where('currency', $group->currency)
                ->where('amount_minor', $group->amount_minor)
                ->whereDate('occurred_on', $group->occurred_on)
                ->where('status', '!=', MovementStatus::Voided->value)
                ->select(['calculation'])
                ->get();
            $importRowIds = $legs
                ->map(static fn (MoneyMovement $leg): string => is_string($leg->calculation['import_row_id'] ?? null) ? $leg->calculation['import_row_id'] : '')
                ->unique()
                ->all();
            if ($importRowIds !== [] && $importRowIds !== ['']) {
                continue;
            }
            $duplicateReferences[] = [
                'source_reference' => $group->source_reference,
                'currency' => $group->currency,
                'amount_minor' => (int) $group->amount_minor,
                'occurred_on' => $group->occurred_on->format('Y-m-d'),
                'count' => (int) $group->aggregate_count,
            ];
            if (count($duplicateReferences) >= 20) {
                break;
            }
        }

        $unmatchedImports = ImportRow::query()
            ->whereHas('batch', fn (Builder $query): Builder => $query->where('profile_id', $profile->getKey())->where('created_by', $viewer->getKey()))
            ->where('status', ImportRowStatus::Pending->value)
            ->whereNull('suggested_obligation_id')
            ->latest('created_at')
            ->limit(20)
            ->get()
            ->map(static fn (ImportRow $row): array => [
                'amount_minor' => $row->amount_minor,
                'currency' => $row->currency,
                'occurred_on' => $row->occurred_on?->format('d M Y'),
                'description' => $row->description,
                'unknown_fields' => $row->unknown_fields ?? [],
            ])->values()->all();

        $recentWithoutReference = MoneyMovement::query()
            ->whereIn('obligation_id', clone $obligationIds)
            ->where('status', MovementStatus::Confirmed->value)
            ->whereNull('source_reference')
            ->where('occurred_on', '>=', now()->subDays(90)->toDateString())
            ->count();

        return [
            'awaiting_confirmation' => $awaiting,
            'duplicate_references' => $duplicateReferences,
            'unmatched_imports' => $unmatchedImports,
            'confirmed_without_reference_90d' => $recentWithoutReference,
        ];
    }
}

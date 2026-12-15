<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Queries\BankReferenceDuplicate;
use App\Features\PromiseTracker\Domain\Queries\MoneyBalanceQuery;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use App\Features\PromiseTracker\Models\ImportBatch;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;

final readonly class ImportMatcher
{
    public function __construct(
        private MoneyBalanceQuery $moneyBalanceQuery,
        private RecordVisibilityQuery $recordVisibilityQuery,
        private BankReferenceDuplicate $bankReferenceDuplicate,
    ) {}

    public function isPossibleDuplicate(ImportRow $row, Obligation $obligation, ?int $amountMinor = null, ?string $currency = null, ?string $occurredOn = null): bool
    {
        $amountMinor ??= $row->amount_minor;
        $currency ??= $row->currency;
        $occurredOn ??= $row->occurred_on?->toDateString();
        if ($amountMinor === null || $currency === null || $occurredOn === null) {
            return false;
        }

        $byAmount = MoneyMovement::query()
            ->where('obligation_id', $obligation->getKey())
            ->where('currency', $currency)
            ->where('amount_minor', $amountMinor)
            ->where('occurred_on', $occurredOn)
            ->where('status', '!=', MovementStatus::Voided->value)
            ->exists();
        if ($byAmount) {
            return true;
        }
        $reference = $row->external_reference;
        if ($reference === null) {
            return false;
        }
        $row->loadMissing('batch');

        return $this->bankReferenceDuplicate->exists(
            (string) $row->batch->profile_id,
            $reference,
            $amountMinor,
            $currency,
            $occurredOn,
            includeProposed: true,
        );
    }

    public function suggestForBatch(ImportBatch $batch, User $user): void
    {
        abort_unless($batch->created_by === $user->getKey(), 403);
        $batch->loadMissing('profile');
        $currencies = $batch->rows()->distinct()->pluck('currency');
        if ($currencies->isEmpty()) {
            return;
        }

        $visibleRecords = $this->recordVisibilityQuery->forProfile($batch->profile, $user)
            ->where('is_archived', false)
            ->select('records.id');
        $obligations = Obligation::query()
            ->whereIn('record_id', $visibleRecords)
            ->where('subject_type', SubjectType::Money->value)
            ->where('status', ObligationStatus::Open->value)
            ->whereHas('moneySubject', fn (Builder $query): Builder => $query->whereIn('currency', $currencies))
            ->with('moneySubject')
            ->get();
        $balances = $this->moneyBalanceQuery->forObligations(array_values($obligations->map(static fn (Obligation $obligation): string => (string) $obligation->getKey())->all()));
        $candidates = [];
        foreach ($obligations as $obligation) {
            $currency = $obligation->moneySubject?->currency;
            if ($currency === null) {
                continue;
            }
            $balance = $balances[(string) $obligation->getKey()][$currency] ?? 0;
            if ($balance > 0) {
                $candidates[$currency][] = [
                    'obligation' => $obligation,
                    'balance' => $balance,
                    'title' => StringNormalizer::lowercase((string) $obligation->title),
                ];
            }
        }

        $batch->rows()->eachById(function (ImportRow $row) use ($candidates, $batch): void {
            if ($row->amount_minor === null || $row->currency === null || $row->occurred_on === null) {
                return;
            }
            $description = StringNormalizer::lowercase((string) ($row->description ?? $row->party_name ?? ''));
            $ranked = [];

            foreach ($candidates[$row->currency] ?? [] as $candidate) {
                if ($candidate['balance'] < $row->amount_minor) {
                    continue;
                }
                $obligation = $candidate['obligation'];
                $nameMatch = $description !== '' && (str_contains($candidate['title'], $description) || str_contains($description, $candidate['title'])) ? 0 : 1;
                $dateDistance = abs($obligation->due_on?->diffInDays($row->occurred_on) ?? 3650);
                $ranked[] = [
                    'obligation' => $obligation,
                    'balance' => $candidate['balance'],
                    'nameMatch' => $nameMatch,
                    'dateDistance' => $dateDistance,
                    'rank' => [$nameMatch, $dateDistance, (string) $obligation->getKey()],
                ];
            }

            usort($ranked, static fn (array $left, array $right): int => $left['rank'] <=> $right['rank']);

            $unknowns = array_values(array_diff($row->unknown_fields ?? [], ['obligation', 'ambiguous_match', 'possible_duplicate']));
            if ($ranked === []) {
                $unknowns[] = 'obligation';
                $row->forceFill(['unknown_fields' => $unknowns, 'confidence_bps' => null])->save();

                return;
            }

            $best = $ranked[0];
            $confidence = 5000
                + ($best['nameMatch'] === 0 ? 3000 : 0)
                + ($best['dateDistance'] <= 7 ? 2000 : ($best['dateDistance'] <= 30 ? 1000 : 0))
                + ($best['balance'] === $row->amount_minor ? 1000 : 0);
            $confidence = min($confidence, 9500);

            if (isset($ranked[1]) && $ranked[1]['nameMatch'] === $best['nameMatch'] && abs($ranked[1]['dateDistance'] - $best['dateDistance']) <= 7) {
                $unknowns[] = 'ambiguous_match';
            }

            $duplicate = MoneyMovement::query()
                ->join('obligations', 'obligations.id', '=', 'money_movements.obligation_id')
                ->join('records', 'records.id', '=', 'obligations.record_id')
                ->where('records.profile_id', $batch->profile_id)
                ->where('money_movements.currency', $row->currency)
                ->where('money_movements.amount_minor', $row->amount_minor)
                ->where('money_movements.occurred_on', $row->occurred_on->toDateString())
                ->where('money_movements.status', '!=', MovementStatus::Voided->value)
                ->exists()
                || ($row->external_reference !== null && $this->bankReferenceDuplicate->exists(
                    (string) $batch->profile_id,
                    $row->external_reference,
                    $row->amount_minor,
                    $row->currency,
                    $row->occurred_on->toDateString(),
                    includeProposed: true,
                ));
            if ($duplicate) {
                $unknowns[] = 'possible_duplicate';
                $confidence = min($confidence, 4000);
            }

            $obligation = $best['obligation'];
            $row->forceFill([
                'suggested_obligation_id' => $obligation->getKey(),
                'suggested_entry' => ($obligation->direction === Direction::Payable ? MoneyEntry::Payment : MoneyEntry::Collection)->value,
                'confidence_bps' => $confidence,
                'unknown_fields' => $unknowns,
            ])->save();
        }, 200);
    }
}

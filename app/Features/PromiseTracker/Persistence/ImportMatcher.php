<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Queries\MoneyBalanceQuery;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use App\Features\PromiseTracker\Models\ImportBatch;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;

final readonly class ImportMatcher
{
    public function __construct(
        private MoneyBalanceQuery $moneyBalanceQuery,
        private RecordVisibilityQuery $recordVisibilityQuery,
    ) {}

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

        $batch->rows()->eachById(function (ImportRow $row) use ($candidates): void {
            $description = StringNormalizer::lowercase((string) $row->description);
            $best = null;
            $bestRank = null;

            foreach ($candidates[$row->currency] ?? [] as $candidate) {
                if ($candidate['balance'] < $row->amount_minor) {
                    continue;
                }
                $obligation = $candidate['obligation'];
                $nameMatch = $description !== '' && str_contains($candidate['title'], $description) ? 0 : 1;
                $dateDistance = abs($obligation->due_on?->diffInDays($row->occurred_on) ?? 3650);
                $rank = [$nameMatch, $dateDistance, (string) $obligation->getKey()];
                if ($bestRank === null || $rank < $bestRank) {
                    $best = $obligation;
                    $bestRank = $rank;
                }
            }

            if ($best === null) {
                return;
            }

            $row->forceFill([
                'suggested_obligation_id' => $best->getKey(),
                'suggested_entry' => ($best->direction === Direction::Payable ? MoneyEntry::Payment : MoneyEntry::Collection)->value,
            ])->save();
        }, 200);
    }
}

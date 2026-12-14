<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;

class OffsetSuggestions
{
    public function __construct(
        private readonly OutstandingBalance $outstandingBalance,
        private readonly RecordVisibilityQuery $recordVisibilityQuery,
    ) {}

    /**
     * @return list<array{key: string, payable_id: string, payable_title: string, receivable_id: string, receivable_title: string, currency: string, amount_minor: int}>
     */
    public function forParty(Party $party, User $viewer): array
    {
        $recordQuery = Record::query()
            ->where('profile_id', $party->profile_id)
            ->where('is_archived', false)
            ->whereHas('partyLinks', fn (Builder $query): Builder => $query
                ->where('party_id', $party->getKey())
                ->where('role', PartyRole::Counterparty->value)
                ->where('is_primary', true));
        $records = $this->recordVisibilityQuery->forUser($recordQuery, $viewer)
            ->with(['obligations.moneySubject', 'obligations.shares'])
            ->oldest('created_at')
            ->get();
        $payable = [];
        $receivable = [];

        $obligations = $records->flatMap(static fn (Record $record) => $record->obligations)
            ->filter(static fn (Obligation $obligation): bool => $obligation->subject_type === SubjectType::Money && $obligation->status === ObligationStatus::Open && $obligation->shares->isEmpty())
            ->values();
        $balances = $this->outstandingBalance->forObligations($obligations);

        foreach ($obligations as $obligation) {
            $currency = $obligation->moneySubject?->currency;
            if ($currency === null) {
                continue;
            }
            $balance = $balances[(string) $obligation->getKey()][$currency] ?? 0;
            if ($balance === 0) {
                continue;
            }
            $item = ['obligation' => $obligation, 'balance' => abs($balance), 'currency' => $currency];
            if ($obligation->direction->forBalance($balance) === Direction::Payable) {
                $payable[] = $item;
            } else {
                $receivable[$currency][] = $item;
            }
        }

        $suggestions = [];
        foreach ($payable as $payableItem) {
            foreach ($receivable[$payableItem['currency']] ?? [] as $receivableItem) {
                /** @var Obligation $payableObligation */
                $payableObligation = $payableItem['obligation'];
                /** @var Obligation $receivableObligation */
                $receivableObligation = $receivableItem['obligation'];
                $key = $payableObligation->getKey().':'.$receivableObligation->getKey();
                $suggestions[] = [
                    'key' => $key,
                    'payable_id' => (string) $payableObligation->getKey(),
                    'payable_title' => $payableObligation->title,
                    'receivable_id' => (string) $receivableObligation->getKey(),
                    'receivable_title' => $receivableObligation->title,
                    'currency' => $payableItem['currency'],
                    'amount_minor' => min($payableItem['balance'], $receivableItem['balance']),
                ];
            }
        }

        return $suggestions;
    }
}

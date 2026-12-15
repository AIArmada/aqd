<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\ShareMode;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\HouseholdSplit;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationShare;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordParty;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** @phpstan-type Exposure array{to_pay: array<string, int>, to_receive: array<string, int>, inactive: array<string, int>, open_count: int, paused_count: int, disputed_count: int, settled_count: int, inactive_count: int} */
final readonly class PartyExposure
{
    public function __construct(
        private MoneyBalanceQuery $moneyBalanceQuery,
        private RecordVisibilityQuery $recordVisibilityQuery,
        private HouseholdSplit $shareAllocator,
    ) {}

    /**
     * @param  list<string>|null  $recordIds
     * @return Exposure
     */
    public function forParty(Party $party, User $viewer, ?array $recordIds = null): array
    {
        return $this->forProfilePartyIds((string) $party->profile_id, [(string) $party->getKey()], $viewer, $recordIds)[(string) $party->getKey()];
    }

    /**
     * @param  Collection<int, Party>  $parties
     * @return array<string, Exposure>
     */
    public function forParties(Collection $parties, User $viewer): array
    {
        $exposures = [];
        foreach ($parties->groupBy('profile_id') as $profileId => $profileParties) {
            $partyIds = array_values($profileParties->map(static fn (Party $party): string => (string) $party->getKey())->unique()->all());
            foreach (array_chunk($partyIds, 1000) as $batch) {
                $exposures += $this->forProfilePartyIds((string) $profileId, $batch, $viewer);
            }
        }

        return $exposures;
    }

    /**
     * @param  list<string>  $partyIds
     * @param  list<string>|null  $recordIds
     * @return array<string, Exposure>
     */
    private function forProfilePartyIds(string $profileId, array $partyIds, User $viewer, ?array $recordIds = null): array
    {
        /** @var array<string, Exposure> $exposures */
        $exposures = array_fill_keys($partyIds, [
            'to_pay' => [],
            'to_receive' => [],
            'inactive' => [],
            'open_count' => 0,
            'paused_count' => 0,
            'disputed_count' => 0,
            'settled_count' => 0,
            'inactive_count' => 0,
        ]);

        $visiblePartyIds = Party::query()->where('profile_id', $profileId)->visibleTo($viewer)->whereKey($partyIds)->select('parties.id');
        $visibleRecords = Record::query()
            ->where('profile_id', $profileId)
            ->where(function (Builder $query) use ($visiblePartyIds): void {
                $query->whereHas('partyLinks', fn (Builder $links): Builder => $links
                    ->whereIn('party_id', clone $visiblePartyIds)
                    ->where('role', PartyRole::Counterparty->value)
                    ->where('is_primary', true))
                    ->orWhereHas('obligations.shares', fn (Builder $shares): Builder => $shares->whereIn('party_id', clone $visiblePartyIds));
            });
        $visibleRecords = $this->recordVisibilityQuery->forUser($visibleRecords, $viewer)
            ->where('records.is_archived', false)
            ->select('records.id');
        if ($recordIds !== null) {
            $visibleRecords = $this->recordVisibilityQuery->withinIds($visibleRecords, $recordIds);
        }
        $obligations = Obligation::query()
            ->whereIn('record_id', $visibleRecords)
            ->with([
                'shares' => fn ($shares) => $shares->withExists(['party as viewer_party_visible' => fn (Builder $party): Builder => $party->whereIn('parties.id', clone $visiblePartyIds)]),
                'record.partyLinks' => fn ($links) => $links->whereIn('party_id', clone $visiblePartyIds),
            ])
            ->get();

        $hasFixedShares = $obligations->contains(static fn (Obligation $obligation): bool => $obligation->subject_type === SubjectType::Money
            && $obligation->shares->isNotEmpty()
            && $obligation->shares->every(static fn (ObligationShare $share): bool => $share->mode === ShareMode::Fixed));
        if ($hasFixedShares) {
            $obligations->loadMissing('moneySubject');
        }

        $moneyObligationIds = $obligations
            ->filter(static fn (Obligation $obligation): bool => $obligation->subject_type === SubjectType::Money)
            ->map(static fn (Obligation $obligation): string => (string) $obligation->getKey())
            ->values()
            ->all();
        $balances = $this->moneyBalanceQuery->forObligations(array_values($moneyObligationIds));
        $attributedReductions = $this->attributedReductions($obligations, $balances);

        foreach ($obligations as $obligation) {
            $shares = $obligation->shares;
            $involved = $shares->isNotEmpty()
                ? $shares->filter(static fn (ObligationShare $share): bool => (bool) $share->getAttribute('viewer_party_visible'))->map(static fn (ObligationShare $share): string => (string) $share->party_id)
                : $obligation->record->partyLinks
                    ->filter(static fn (RecordParty $link): bool => $link->role === PartyRole::Counterparty && $link->is_primary)
                    ->map(static fn (RecordParty $link): string => (string) $link->party_id);
            $involvedIds = array_keys(array_intersect_key(array_fill_keys($involved->all(), true), $exposures));

            if ($involvedIds === []) {
                continue;
            }

            $status = match ($obligation->status) {
                ObligationStatus::Open => 'open_count',
                ObligationStatus::Paused => 'paused_count',
                ObligationStatus::Disputed => 'disputed_count',
                ObligationStatus::Settled => 'settled_count',
            };
            foreach ($involvedIds as $partyId) {
                $exposure = $exposures[$partyId];
                $exposure[$status]++;
                if (! $obligation->isActive()) {
                    $exposure['inactive_count']++;
                }
                $exposures[$partyId] = $exposure;
            }

            if ($obligation->subject_type !== SubjectType::Money) {
                continue;
            }

            $shareBps = $shares->map(static fn (ObligationShare $share): array => [
                'party_id' => (string) $share->party_id,
                'share_bps' => (int) $share->share_bps,
            ])->values()->all();
            $fixedMode = $shares->isNotEmpty() && $shares->every(static fn (ObligationShare $share): bool => $share->mode === ShareMode::Fixed);
            $fixedMinor = [];
            if ($fixedMode) {
                foreach ($shares as $share) {
                    $fixedMinor[(string) $share->party_id] = (int) $share->fixed_minor;
                }
            }
            $subjectCurrency = $fixedMode ? $obligation->moneySubject?->currency : null;

            foreach ($balances[(string) $obligation->getKey()] ?? [] as $currency => $balance) {
                if ($balance === 0) {
                    continue;
                }

                $amounts = $shareBps === []
                    ? array_fill_keys($involvedIds, abs($balance))
                    : $this->shareAllocator->custom(abs($balance), array_values($shareBps));
                if ($fixedMode && $currency === $subjectCurrency) {
                    $amounts = [];
                    foreach ($involvedIds as $partyId) {
                        $remaining = ($fixedMinor[$partyId] ?? 0) - ($attributedReductions[(string) $obligation->getKey()][$partyId][$currency] ?? 0);
                        $amounts[$partyId] = max(0, $remaining);
                    }
                }
                $bucket = $obligation->isActive() ? $obligation->direction->bucketForBalance($balance) : 'inactive';

                foreach ($involvedIds as $partyId) {
                    $amount = $amounts[$partyId] ?? 0;
                    if ($amount !== 0) {
                        $exposure = $exposures[$partyId];
                        $exposure[$bucket][$currency] = Money::addMinor($exposure[$bucket][$currency] ?? 0, $amount);
                        $exposures[$partyId] = $exposure;
                    }
                }
            }
        }

        return $exposures;
    }

    /**
     * Confirmed per-party reductions of the outstanding balance, keyed by
     * obligation id, then party id, then currency. Only settlement entries
     * attributed to a party count; unattributed money stays at the
     * obligation level and never reduces another party's fixed share.
     *
     * @param  Collection<int, Obligation>  $obligations
     * @param  array<string, array<string, int>>  $balances
     * @return array<string, array<string, array<string, int>>>
     */
    private function attributedReductions(Collection $obligations, array $balances): array
    {
        $fixedObligations = $obligations->filter(static fn (Obligation $obligation): bool => $obligation->subject_type === SubjectType::Money
            && $obligation->shares->isNotEmpty()
            && $obligation->shares->every(static fn (ObligationShare $share): bool => $share->mode === ShareMode::Fixed));
        if ($fixedObligations->isEmpty()) {
            return [];
        }

        $directions = $fixedObligations->mapWithKeys(static fn (Obligation $obligation): array => [(string) $obligation->getKey() => $obligation->direction]);
        $reductions = [];

        MoneyMovement::query()
            ->whereIn('obligation_id', $directions->keys()->all())
            ->whereNotNull('party_id')
            ->where('status', MovementStatus::Confirmed->value)
            ->whereIn('entry', [MoneyEntry::Payment->value, MoneyEntry::Collection->value, MoneyEntry::Forgiveness->value, MoneyEntry::WriteOff->value, MoneyEntry::Offset->value])
            ->select(['obligation_id', 'party_id', 'currency', 'entry', 'amount_minor'])
            ->orderBy('obligation_id')
            ->orderBy('id')
            ->chunk(1000, function (Collection $movements) use (&$reductions, $directions, $balances): void {
                foreach ($movements as $movement) {
                    $obligationId = (string) $movement->obligation_id;
                    $currency = (string) $movement->currency;
                    $balance = $balances[$obligationId][$currency] ?? 0;
                    $signed = $movement->entry->signedEffectForBalance($directions[$obligationId], $balance);
                    $delta = $signed === -1 ? (int) $movement->amount_minor : -(int) $movement->amount_minor;
                    $partyId = (string) $movement->party_id;
                    $reductions[$obligationId][$partyId][$currency] = Money::addMinor($reductions[$obligationId][$partyId][$currency] ?? 0, $delta);
                }
            });

        return $reductions;
    }
}

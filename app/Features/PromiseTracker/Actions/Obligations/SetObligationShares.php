<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Actions\Data\SetObligationSharesData;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\ShareMode;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\HouseholdSplit;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class SetObligationShares
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly RecordWriteLock $writeLock,
        private readonly OutstandingBalance $outstandingBalance,
        private readonly HouseholdSplit $split,
    ) {}

    public function handle(User $user, Obligation $obligation, SetObligationSharesData $data): void
    {
        DB::transaction(function () use ($user, $obligation, $data): void {
            $lockedObligation = $this->writeLock->obligation($obligation);
            $lockedObligation->load('record.profile', 'shares', 'moneySubject');
            $record = $lockedObligation->record;
            Gate::forUser($user)->authorize('recordMovement', $lockedObligation);

            if ($lockedObligation->subject_type !== SubjectType::Money || $lockedObligation->moneySubject === null) {
                throw ValidationException::withMessages(['shares' => __('promises.money_shares_only')]);
            }

            $fixedMinorByParty = $this->fixedMinorByParty($lockedObligation, $data);

            if ($fixedMinorByParty === null && $data->shares !== [] && array_sum(array_column($data->shares, 'shareBps')) !== 10000) {
                throw ValidationException::withMessages(['shares' => __('promises.shares_sum_invalid')]);
            }

            $partyIds = array_column($data->shares, 'partyId');
            $profilePartyIds = Party::query()->inNamespace($record->visibility->partyOwnerId($user->getKey()))
                ->where('profile_id', $lockedObligation->record->profile_id)
                ->where('status', PartyStatus::Active->value)
                ->whereIn('id', $partyIds)
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            if (count($profilePartyIds) !== count($partyIds)) {
                throw ValidationException::withMessages(['shares' => __('promises.share_party_invalid')]);
            }

            $before = $lockedObligation->shares->map(static fn ($share): array => [
                'party_id' => $share->party_id,
                'share_bps' => $share->share_bps,
                'mode' => $share->mode->value,
                'fixed_minor' => $share->fixed_minor,
                'baseline_minor' => $share->baseline_minor,
            ])->values()->all();
            $lockedObligation->shares()->delete();

            $baselineByParty = $fixedMinorByParty ?? $this->percentageBaselineByParty($lockedObligation, $data);
            $derivedBps = $fixedMinorByParty === null ? [] : $this->split->fixedToBps($fixedMinorByParty);
            foreach ($data->shares as $share) {
                $lockedObligation->shares()->create([
                    'party_id' => $share['partyId'],
                    'share_bps' => $fixedMinorByParty === null ? $share['shareBps'] : $derivedBps[$share['partyId']],
                    'mode' => $fixedMinorByParty === null ? ShareMode::Percentage : ShareMode::Fixed,
                    'fixed_minor' => $fixedMinorByParty[$share['partyId']] ?? null,
                    'baseline_minor' => $baselineByParty[$share['partyId']] ?? null,
                ]);
            }

            $after = $lockedObligation->shares()->orderBy('party_id')->get()->map(static fn ($share): array => [
                'party_id' => $share->party_id,
                'share_bps' => $share->share_bps,
                'mode' => $share->mode->value,
                'fixed_minor' => $share->fixed_minor,
                'baseline_minor' => $share->baseline_minor,
            ])->values()->all();

            $this->activityLogger->record(
                $lockedObligation->record->profile,
                $user,
                $lockedObligation,
                'obligation_shares_updated',
                before: ['shares' => $before],
                after: ['shares' => $after],
            );
        });
    }

    /**
     * Immutable exact allocation of the current outstanding balance for
     * percentage shares, stored once so later payments by one party can
     * never reallocate another party's share.
     *
     * @return array<string, int>
     */
    private function percentageBaselineByParty(Obligation $obligation, SetObligationSharesData $data): array
    {
        if ($data->shares === []) {
            return [];
        }

        $currency = $obligation->moneySubject?->currency;
        if ($currency === null) {
            return [];
        }

        $outstanding = abs($this->outstandingBalance->forObligation($obligation)[$currency] ?? 0);

        return $this->split->custom($outstanding, array_map(static fn (array $share): array => [
            'party_id' => $share['partyId'],
            'share_bps' => (int) $share['shareBps'],
        ], $data->shares));
    }

    /**
     * @return array<string, int>|null Fixed minor units by party, or null for percentage mode.
     */
    private function fixedMinorByParty(Obligation $obligation, SetObligationSharesData $data): ?array
    {
        if (! $data->isFixed()) {
            return null;
        }

        $currency = $obligation->moneySubject?->currency;
        if ($currency === null) {
            throw ValidationException::withMessages(['shares' => __('promises.money_shares_only')]);
        }
        $amounts = [];
        foreach ($data->shares as $share) {
            try {
                $money = Money::parseMajor((string) $share['fixedAmount'], $currency);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['shares' => __($exception->getMessage())]);
            }
            if ($money->amountMinor <= 0) {
                throw ValidationException::withMessages(['shares' => __('promises.fixed_share_positive')]);
            }
            $amounts[$share['partyId']] = $money->amountMinor;
        }

        $balances = $this->outstandingBalance->forObligation($obligation);
        $outstanding = $balances[$currency] ?? 0;
        foreach ($balances as $balanceCurrency => $balance) {
            if ($balanceCurrency !== $currency && $balance !== 0) {
                throw ValidationException::withMessages(['shares' => __('promises.fixed_share_single_currency')]);
            }
        }
        if ($outstanding <= 0) {
            throw ValidationException::withMessages(['shares' => __('promises.fixed_share_no_outstanding')]);
        }

        try {
            return $this->split->fixed($outstanding, $amounts);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['shares' => __('promises.fixed_shares_sum_invalid')]);
        }
    }
}

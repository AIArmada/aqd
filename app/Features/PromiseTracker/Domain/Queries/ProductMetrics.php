<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\LegacyAccessRequest;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final readonly class ProductMetrics
{
    public function __construct(
        private RecordVisibilityQuery $visibility,
        private MoneyBalanceQuery $moneyBalanceQuery,
    ) {}

    /**
     * Counts only: no amounts, titles, names or other raw financial data leave this query.
     *
     * @return array<string, mixed>
     */
    public function forProfile(FinancialProfile $profile, User $viewer): array
    {
        $recordIds = $this->visibility->forProfile($profile, $viewer)->select('records.id');
        $obligationIds = Obligation::query()->whereIn('record_id', clone $recordIds)->select('obligations.id');

        $statusCounts = Obligation::query()
            ->whereIn('record_id', clone $recordIds)
            ->selectRaw('status, count(*) as aggregate_count')
            ->groupBy('status')
            ->pluck('aggregate_count', 'status');

        $balances = $this->moneyBalanceQuery->forObligations(array_values(
            Obligation::query()->whereIn('record_id', clone $recordIds)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all(),
        ));
        $lastConfirmed = MoneyMovement::query()
            ->whereIn('obligation_id', clone $obligationIds)
            ->where('status', MovementStatus::Confirmed->value)
            ->selectRaw('obligation_id, max(occurred_on) as last_on')
            ->groupBy('obligation_id')
            ->pluck('last_on', 'obligation_id');
        $stale = 0;
        foreach ($balances as $obligationId => $perCurrency) {
            $hasBalance = array_filter($perCurrency, static fn (int $amount): bool => $amount !== 0) !== [];
            $last = $lastConfirmed[$obligationId] ?? null;
            if ($hasBalance && ($last === null || Carbon::parse((string) $last)->lt(now()->subDays(90)))) {
                $stale++;
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'records' => (clone $recordIds)->count(),
            'obligations_open' => (int) ($statusCounts[ObligationStatus::Open->value] ?? 0),
            'obligations_paused' => (int) ($statusCounts[ObligationStatus::Paused->value] ?? 0),
            'obligations_disputed' => (int) ($statusCounts[ObligationStatus::Disputed->value] ?? 0),
            'obligations_settled' => (int) ($statusCounts[ObligationStatus::Settled->value] ?? 0),
            'acknowledged_shares' => RecordShare::query()->whereIn('record_id', clone $recordIds)->whereNotNull('acknowledged_at')->count(),
            'proposals_accepted' => RecordProposal::query()->whereIn('record_id', clone $recordIds)->where('status', ProposalStatus::Accepted->value)->count(),
            'payments_awaiting_confirmation' => MoneyMovement::query()
                ->whereIn('obligation_id', clone $obligationIds)
                ->where('status', MovementStatus::Proposed->value)
                ->where('verification_level', VerificationLevel::Reported->value)
                ->count(),
            'stale_open_balances' => $stale,
            'pending_captures' => ImportRow::query()
                ->whereHas('batch', fn (Builder $query): Builder => $query->where('profile_id', $profile->getKey())->where('created_by', $viewer->getKey()))
                ->where('status', ImportRowStatus::Pending->value)
                ->count(),
            'trusted_contacts_verified' => TrustedContact::query()->where('financial_profile_id', $profile->getKey())->where('status', TrustedContactStatus::Verified->value)->count(),
            'trusted_contact_reviews_overdue' => TrustedContact::query()->where('financial_profile_id', $profile->getKey())->where('status', TrustedContactStatus::Verified->value)->where('review_due_at', '<', now())->count(),
            'legacy_access_approved' => LegacyAccessRequest::query()->where('financial_profile_id', $profile->getKey())->where('status', 'approved')->where(fn (Builder $query): Builder => $query->whereNull('access_expires_at')->orWhere('access_expires_at', '>', now()))->count(),
        ];
    }
}

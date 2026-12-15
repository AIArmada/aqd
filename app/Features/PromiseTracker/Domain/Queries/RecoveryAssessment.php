<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Planning\CashFlowOptions;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\User;

/**
 * Recovery framing over the deterministic cash forecast.
 *
 * Recovery is derived, never stored: when dated requirements exceed dated
 * means, essentials and reserves stay protected and the user is pointed at
 * early discussion and existing pause/help flows. No score, no escalation,
 * no automated contact.
 */
final readonly class RecoveryAssessment
{
    public function __construct(private CashFlowForecast $forecast) {}

    /**
     * @return array{
     *     in_recovery: bool,
     *     protected_minor: int,
     *     capacity_minor: int,
     *     required_minimums_minor: int,
     *     shortfall_minor: int,
     *     first_shortfall_on: string|null,
     *     shortfall_count: int,
     *     actions: list<string>,
     * }
     */
    public function forPeriod(User $user, BudgetPeriod $period, ?CashFlowOptions $options = null): array
    {
        $forecast = $this->forecast->forPeriod($user, $period, $options);
        $inRecovery = ! $forecast['feasible'];

        return [
            'in_recovery' => $inRecovery,
            'protected_minor' => $forecast['protected_minor'],
            'capacity_minor' => $period->capacity(),
            'required_minimums_minor' => $forecast['total_required_minor'],
            'shortfall_minor' => max($forecast['minimum_balance_minor'] < 0 ? abs($forecast['minimum_balance_minor']) : 0, $forecast['undated_shortfall_minor']),
            'first_shortfall_on' => $forecast['first_shortfall_on'],
            'shortfall_count' => count($forecast['shortfall_dates']),
            'actions' => $inRecovery
                ? ['plans.recovery_action_talk_early', 'plans.recovery_action_protect_essentials', 'plans.recovery_action_seek_help']
                : [],
        ];
    }
}

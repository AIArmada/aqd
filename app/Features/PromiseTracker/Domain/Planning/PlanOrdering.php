<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Planning;

use App\Features\PromiseTracker\Domain\Enums\PlanStrategy;
use Brick\Math\BigDecimal;

/**
 * Shared deterministic funding order for repayment candidates.
 *
 * GeneratePlan persists allocations in this order; scenario previews reuse the
 * same order without writing. One canonical ordering, no parallel engine.
 */
final readonly class PlanOrdering
{
    /**
     * @param  list<array{obligation_id: string, balance_minor: int, due_on: int|null, annual_rate: string}>  $candidates
     * @return list<string> Obligation ids in funding order.
     */
    public function rank(array $candidates, PlanStrategy $strategy): array
    {
        $ranked = array_map(static fn (array $candidate): array => [
            'obligation_id' => (string) $candidate['obligation_id'],
            'balance' => (int) $candidate['balance_minor'],
            'due_on' => $candidate['due_on'] ?? PHP_INT_MAX,
            'annual_rate' => BigDecimal::of((string) $candidate['annual_rate']),
        ], $candidates);

        usort($ranked, static function (array $left, array $right) use ($strategy): int {
            $comparison = match ($strategy) {
                PlanStrategy::Snowball => $left['balance'] <=> $right['balance'],
                PlanStrategy::Avalanche => $right['annual_rate']->compareTo($left['annual_rate']),
                PlanStrategy::DueDate => 0,
            };
            if ($comparison !== 0) {
                return $comparison;
            }

            return $left['due_on'] <=> $right['due_on']
                ?: ($strategy === PlanStrategy::DueDate ? $right['balance'] <=> $left['balance'] : 0)
                ?: $left['obligation_id'] <=> $right['obligation_id'];
        });

        return array_map(static fn (array $candidate): string => $candidate['obligation_id'], $ranked);
    }
}

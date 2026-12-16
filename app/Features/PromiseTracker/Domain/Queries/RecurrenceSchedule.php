<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\DueAdjustment;
use App\Features\PromiseTracker\Domain\Enums\RecurrenceFrequency;
use App\Features\PromiseTracker\Models\ObligationRecurrence;
use Carbon\CarbonImmutable;

/**
 * Ungenerated recurrence occurrences due on or before a window end.
 *
 * Pure schedule arithmetic over the stored rule: sequences at or below
 * $fromSequence and sequences already generated as obligations are skipped,
 * so projected occurrences never double-count generated ones.
 */
final readonly class RecurrenceSchedule
{
    private const int MAX_ITERATIONS = 10000;

    /**
     * @param  list<int>  $existingSequences
     * @return list<array{sequence: int, due_on: string}>
     */
    public function occurrences(ObligationRecurrence $rule, string $windowEnd, int $fromSequence, array $existingSequences, string $timezone): array
    {
        $existing = array_fill_keys($existingSequences, true);
        $results = [];
        $sequence = max($fromSequence, 0);

        for ($iteration = 0; $iteration < self::MAX_ITERATIONS; $iteration++) {
            $sequence++;
            $dueOn = $this->dueOn($rule, $sequence, $timezone);
            if ($rule->end_on !== null && $dueOn->gt($this->localDate($rule->end_on, $timezone))) {
                break;
            }
            if ($dueOn->toDateString() > $windowEnd) {
                break;
            }
            if (isset($existing[$sequence])) {
                continue;
            }

            $results[] = ['sequence' => $sequence, 'due_on' => $dueOn->toDateString()];
        }

        return $results;
    }

    public function dueOn(ObligationRecurrence $rule, int $sequence, string $timezone): CarbonImmutable
    {
        $base = $this->localDate($rule->start_on, $timezone);
        $due = $rule->frequency === RecurrenceFrequency::Weekly
            ? $base->addWeeks(($sequence - 1) * $rule->interval_count)
            : $base->addMonthsNoOverflow(($sequence - 1) * $rule->interval_count);

        return $this->adjustForWeekend($due, $rule->due_adjustment);
    }

    /**
     * A stored date-only value denotes that calendar date in the profile
     * timezone. Extract the Y-m-d value first; converting the stored
     * midnight instant into the profile timezone would shift the day for
     * negative offsets.
     */
    public function localDate(\DateTimeInterface $date, string $timezone): CarbonImmutable
    {
        $parsed = CarbonImmutable::createFromFormat('Y-m-d', CarbonImmutable::instance($date)->toDateString(), $timezone);
        if ($parsed === null) {
            throw new \InvalidArgumentException('Recurrence dates must be valid calendar dates.');
        }

        return $parsed->startOfDay();
    }

    private function adjustForWeekend(CarbonImmutable $due, DueAdjustment $adjustment): CarbonImmutable
    {
        if (! $due->isWeekend() || $adjustment === DueAdjustment::None) {
            return $due;
        }

        if ($adjustment === DueAdjustment::Preceding) {
            $adjusted = $due;

            while ($adjusted->isWeekend()) {
                $adjusted = $adjusted->subDay();
            }

            return $adjusted;
        }

        $following = $due;

        while ($following->isWeekend()) {
            $following = $following->addDay();
        }

        if ($adjustment === DueAdjustment::ModifiedFollowing && $following->month !== $due->month) {
            $adjusted = $due;

            while ($adjusted->isWeekend()) {
                $adjusted = $adjusted->subDay();
            }

            return $adjusted;
        }

        return $following;
    }
}

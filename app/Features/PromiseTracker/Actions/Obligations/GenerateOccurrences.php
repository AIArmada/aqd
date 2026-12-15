<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Actions\Data\PromiseSubjectData;
use App\Features\PromiseTracker\Domain\Enums\DueAdjustment;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\RecurrenceFrequency;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class GenerateOccurrences
{
    private const int MAX_PER_RUN = 120;

    private const int HORIZON_MONTHS = 12;

    public function __construct(
        private readonly AddObligation $addObligation,
        private readonly RecordWriteLock $writeLock,
    ) {}

    /** @return array<int, Obligation> */
    public function handle(User $user, Obligation $parent): array
    {
        $parent->loadMissing('record.profile', 'recurrence');
        Gate::forUser($user)->authorize('update', $parent->record);

        return DB::transaction(function () use ($user, $parent): array {
            $lockedRecord = $this->writeLock->record((string) $parent->record_id);
            $lockedRecord->loadMissing('profile');
            $locked = Obligation::query()->where('record_id', $lockedRecord->getKey())->whereKey($parent->getKey())->lockForUpdate()->firstOrFail();
            $locked->loadMissing('recurrence');
            Gate::forUser($user)->authorize('update', $lockedRecord);

            if ($locked->kind !== ObligationKind::Recurring || $locked->recurrence === null) {
                throw ValidationException::withMessages(['obligation' => 'Occurrences can only be generated from a recurring schedule.']);
            }

            $timezone = $lockedRecord->profile->timezone;
            $rule = $locked->recurrence;
            $today = CarbonImmutable::today($timezone);
            $start = CarbonImmutable::instance($rule->start_on)->setTimezone($timezone)->startOfDay();
            $horizonEnd = ($today->greaterThan($start) ? $today : $start)->addMonthsNoOverflow(self::HORIZON_MONTHS);
            if ($rule->end_on !== null && CarbonImmutable::instance($rule->end_on)->lt($horizonEnd)) {
                $horizonEnd = CarbonImmutable::instance($rule->end_on);
            }

            $existing = $locked->occurrences()->pluck('occurrence_sequence')->map(static fn (mixed $sequence): int => (int) $sequence)->all();
            $created = [];
            $sequence = max($rule->generated_through_sequence, 0);

            while (count($created) < self::MAX_PER_RUN) {
                $sequence++;
                $dueOn = $this->dueOn($rule->start_on, $rule->frequency, $rule->interval_count, $sequence, $timezone, $rule->due_adjustment);
                if ($dueOn->gt($horizonEnd)) {
                    $sequence--;
                    break;
                }
                if (in_array($sequence, $existing, true)) {
                    continue;
                }

                $subject = PromiseSubjectData::fromInput([
                    'subjectType' => 'money',
                    'amount' => Money::majorString($rule->occurrence_amount_minor, $rule->currency),
                ], $rule->currency);
                $created[] = $this->addObligation->handle($user, $lockedRecord, AddObligationData::occurrence(
                    $locked->direction,
                    $locked->title.' #'.$sequence.' ('.$dueOn->toDateString().')',
                    $dueOn->toDateString(),
                    $subject,
                    (string) $locked->getKey(),
                    $sequence,
                ));
            }

            $highest = $existing === [] ? $sequence : max([...$existing, $sequence]);
            $rule->forceFill(['generated_through_sequence' => max($rule->generated_through_sequence, $highest)])->save();

            return $created;
        });
    }

    private function dueOn(\DateTimeInterface $start, RecurrenceFrequency $frequency, int $interval, int $sequence, string $timezone, DueAdjustment $adjustment): CarbonImmutable
    {
        $base = CarbonImmutable::instance($start)->setTimezone($timezone)->startOfDay();
        $due = $frequency === RecurrenceFrequency::Weekly
            ? $base->addWeeks(($sequence - 1) * $interval)
            : $base->addMonthsNoOverflow(($sequence - 1) * $interval);

        return $this->adjustForWeekend($due, $adjustment);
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

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Actions\Data\AddObligationData;
use App\Features\PromiseTracker\Actions\Data\PromiseSubjectData;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\RecurrenceSchedule;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationRecurrence;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class GenerateOccurrences
{
    private const int MAX_PER_RUN = 120;

    private const int MAX_ITERATIONS = 10000;

    private const int HORIZON_MONTHS = 12;

    public function __construct(
        private readonly AddObligation $addObligation,
        private readonly RecordWriteLock $writeLock,
        private readonly RecurrenceSchedule $recurrenceSchedule,
        private readonly ActivityLogger $activityLogger,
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

            return $this->generate($locked, $lockedRecord, $horizonEnd,
                function (int $sequence, CarbonImmutable $dueOn) use ($user, $lockedRecord, $locked, $rule): Obligation {
                    $subject = PromiseSubjectData::fromInput([
                        'subjectType' => 'money',
                        'amount' => Money::majorString($rule->occurrence_amount_minor, $rule->currency),
                    ], $rule->currency);

                    return $this->addObligation->handle($user, $lockedRecord, AddObligationData::occurrence(
                        $locked->direction,
                        $locked->title.' #'.$sequence.' ('.$dueOn->toDateString().')',
                        $dueOn->toDateString(),
                        $subject,
                        (string) $locked->getKey(),
                        $sequence,
                    ));
                });
        });
    }

    /**
     * System materialization of occurrences due on or before today in the
     * profile timezone. No user authority is asserted: eligibility is the
     * locked schedule state itself, and every created occurrence is audited
     * with a null actor and an explicit scheduler marker.
     *
     * @return array<int, Obligation>
     */
    public function handleSystem(Obligation $parent): array
    {
        return DB::transaction(function () use ($parent): array {
            $lockedRecord = $this->writeLock->record((string) $parent->record_id);
            $lockedRecord->loadMissing('profile');
            $locked = Obligation::query()->where('record_id', $lockedRecord->getKey())->whereKey($parent->getKey())->lockForUpdate()->firstOrFail();
            $locked->loadMissing('recurrence');

            if (! $this->systemEligible($locked, $lockedRecord)) {
                return [];
            }

            $rule = $locked->recurrence;
            assert($rule instanceof ObligationRecurrence);
            $timezone = $lockedRecord->profile->timezone;
            $horizonEnd = CarbonImmutable::today($timezone);
            if ($rule->end_on !== null && CarbonImmutable::instance($rule->end_on)->setTimezone($timezone)->startOfDay()->lt($horizonEnd)) {
                $horizonEnd = CarbonImmutable::instance($rule->end_on)->setTimezone($timezone)->startOfDay();
            }

            return $this->generate($locked, $lockedRecord, $horizonEnd,
                fn (int $sequence, CarbonImmutable $dueOn): Obligation => $this->createSystemOccurrence($locked, $lockedRecord, $rule, $sequence, $dueOn));
        });
    }

    private function systemEligible(Obligation $locked, Record $lockedRecord): bool
    {
        return $locked->kind === ObligationKind::Recurring
            && $locked->recurrence !== null
            && $locked->status === ObligationStatus::Open
            && ! $lockedRecord->is_archived
            && ! $lockedRecord->profile->is_archived;
    }

    /**
     * @param  callable(int, CarbonImmutable): Obligation  $create
     * @return array<int, Obligation>
     */
    private function generate(Obligation $locked, Record $lockedRecord, CarbonImmutable $horizonEnd, callable $create): array
    {
        $rule = $locked->recurrence;
        assert($rule instanceof ObligationRecurrence);
        $timezone = $lockedRecord->profile->timezone;
        $existing = $locked->occurrences()->pluck('occurrence_sequence')->map(static fn (mixed $sequence): int => (int) $sequence)->all();
        $created = [];
        $sequence = max($rule->generated_through_sequence, 0);

        for ($iteration = 0; $iteration < self::MAX_ITERATIONS && count($created) < self::MAX_PER_RUN; $iteration++) {
            $sequence++;
            $dueOn = $this->recurrenceSchedule->dueOn($rule, $sequence, $timezone);
            if ($dueOn->gt($horizonEnd)) {
                $sequence--;
                break;
            }
            if (in_array($sequence, $existing, true)) {
                continue;
            }

            $created[] = $create($sequence, $dueOn);
        }

        $highest = $existing === [] ? $sequence : max([...$existing, $sequence]);
        $rule->forceFill(['generated_through_sequence' => max($rule->generated_through_sequence, $highest)])->save();

        return $created;
    }

    private function createSystemOccurrence(Obligation $parent, Record $record, ObligationRecurrence $rule, int $sequence, CarbonImmutable $dueOn): Obligation
    {
        $obligation = $record->obligations()->create([
            'direction' => $parent->direction->value,
            'title' => $parent->title.' #'.$sequence.' ('.$dueOn->toDateString().')',
            'status' => ObligationStatus::Open,
            'subject_type' => SubjectType::Money->value,
            'due_on' => $dueOn->toDateString(),
            'kind' => ObligationKind::Fixed->value,
            'parent_obligation_id' => $parent->getKey(),
            'occurrence_sequence' => $sequence,
        ]);
        $obligation->moneySubject()->create(['currency' => $rule->currency]);
        $opening = $obligation->moneyMovements()->create([
            'entry' => MoneyEntry::OpeningBalance,
            'amount_minor' => $rule->occurrence_amount_minor,
            'currency' => $rule->currency,
            'occurred_on' => today($record->profile->timezone)->toDateString(),
            'status' => MovementStatus::Confirmed,
            'verification_level' => VerificationLevel::Unverified,
            'calculation' => [
                'recurrence_occurrence' => true,
                'parent_obligation_id' => (string) $parent->getKey(),
                'occurrence_sequence' => $sequence,
                'materialized_by' => 'scheduler',
            ],
            'recorded_by' => null,
        ]);
        $this->activityLogger->record(
            $record->profile,
            null,
            $opening,
            'money_movement_recorded',
            after: [
                'entry' => MoneyEntry::OpeningBalance->value,
                'amount_minor' => $rule->occurrence_amount_minor,
                'currency' => $rule->currency,
                'obligation_status' => $obligation->status->value,
                'balances' => [$rule->currency => $rule->occurrence_amount_minor],
            ],
        );
        $this->activityLogger->record(
            $record->profile,
            null,
            $obligation,
            'obligation_added',
            after: [
                'record_id' => $record->getKey(),
                'obligation_id' => $obligation->getKey(),
                'subject_type' => SubjectType::Money->value,
                'direction' => $parent->direction->value,
                'generated_by' => 'scheduler',
                'occurrence_sequence' => $sequence,
                'parent_obligation_id' => (string) $parent->getKey(),
            ],
        );

        return $obligation->load(['moneySubject', 'moneyMovements']);
    }
}

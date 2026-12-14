<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\ReminderStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Instalment;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\Reminder;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

final class DueDateQuery
{
    /**
     * @param  Builder<Record>  $records
     * @return Builder<Record>
     */
    public function overdue(Builder $records, FinancialProfile $profile): Builder
    {
        $date = today($profile->timezone)->toDateString();

        return $records
            ->where('is_archived', false)
            ->whereHas('obligations', function (Builder $obligations) use ($date): void {
                $this->applyOverdueDefinition($obligations, $date);
            });
    }

    /**
     * @param  Builder<Record>  $records
     * @return Builder<Record>
     */
    public function withOverdue(Builder $records, FinancialProfile $profile): Builder
    {
        $date = today($profile->timezone)->toDateString();

        return $records->withExists(['obligations as is_overdue' => function (Builder $obligations) use ($date): void {
            $obligations->where('records.is_archived', false);
            $this->applyOverdueDefinition($obligations, $date);
        }]);
    }

    /**
     * @param  Builder<Record>  $records
     * @return Builder<Record>
     */
    public function dueSoon(Builder $records, FinancialProfile $profile): Builder
    {
        $today = today($profile->timezone);
        $from = $today->toDateString();
        $until = $today->addDays(7)->toDateString();

        return $records
            ->where('is_archived', false)
            ->whereDoesntHave('obligations', function (Builder $obligations) use ($from): void {
                $this->applyOverdueDefinition($obligations, $from);
            })
            ->whereHas('obligations', function (Builder $obligations) use ($from, $until): void {
                $obligations
                    ->where('status', ObligationStatus::Open->value)
                    ->where(function (Builder $query) use ($from, $until): void {
                        $query->where(function (Builder $withoutInstalments) use ($from, $until): void {
                            $withoutInstalments->whereDoesntHave('instalments')->whereBetween('due_on', [$from, $until]);
                        })->orWhere(function (Builder $withInstalments) use ($from, $until): void {
                            $this->whereNextUnpaidInstalment($withInstalments, static function (Builder $instalments) use ($from, $until): void {
                                $instalments->whereBetween('due_on', [$from, $until]);
                            });
                        })->orWhereHas('reminders', function (Builder $reminders) use ($from, $until): void {
                            $reminders
                                ->whereIn('status', [ReminderStatus::Pending->value, ReminderStatus::Snoozed->value])
                                ->whereRaw('COALESCE(snoozed_until, remind_on) BETWEEN ? AND ?', [$from, $until]);
                        });
                    });
            });
    }

    /**
     * @param  Builder<Record>  $records
     * @return Builder<Record>
     */
    public function orderByAttentionDate(Builder $records, FinancialProfile $profile, bool $includeReminders = false): Builder
    {
        $nextInstalment = Instalment::query()->select('due_on')
            ->whereColumn('instalments.obligation_id', 'obligations.id')
            ->whereColumn('paid_minor', '<', 'amount_minor')
            ->oldest('sequence')
            ->limit(1);
        $dueExpression = 'CASE WHEN EXISTS (SELECT 1 FROM instalments WHERE instalments.obligation_id = obligations.id) THEN ('.$nextInstalment->toSql().') ELSE obligations.due_on END';
        $bindings = $nextInstalment->getBindings();

        if ($includeReminders) {
            $today = today($profile->timezone);
            $reminders = Reminder::query()->selectRaw('MIN(COALESCE(snoozed_until, remind_on))')
                ->whereColumn('reminders.obligation_id', 'obligations.id')
                ->whereIn('status', [ReminderStatus::Pending->value, ReminderStatus::Snoozed->value])
                ->whereRaw('COALESCE(snoozed_until, remind_on) BETWEEN ? AND ?', [$today->toDateString(), $today->addDays(7)->toDateString()]);
            $dueExpression = 'LEAST('.$dueExpression.', ('.$reminders->toSql().'))';
            $bindings = [...$bindings, ...$reminders->getBindings()];
        }

        $attentionDate = Obligation::query()
            ->selectRaw('MIN('.$dueExpression.')', $bindings)
            ->whereColumn('obligations.record_id', 'records.id')
            ->where('obligations.status', ObligationStatus::Open->value);

        return $records->orderBy($attentionDate)->oldest('records.created_at')->oldest('records.id');
    }

    public function recordIsOverdue(Record $record): bool
    {
        return $this->overdue(Record::query()->whereKey($record->getKey()), $record->profile)->exists();
    }

    /** @param Builder<Obligation> $obligations */
    private function applyOverdueDefinition(Builder $obligations, string $date): void
    {
        $obligations
            ->where('status', ObligationStatus::Open->value)
            ->where(function (Builder $query) use ($date): void {
                $query->where(function (Builder $withoutInstalments) use ($date): void {
                    $withoutInstalments->whereDoesntHave('instalments')
                        ->whereNotNull('due_on')
                        ->where('due_on', '<', $date);
                })->orWhere(function (Builder $withInstalments) use ($date): void {
                    $this->whereNextUnpaidInstalment($withInstalments, static function (Builder $instalments) use ($date): void {
                        $instalments->where('due_on', '<', $date);
                    });
                });
            });
    }

    /**
     * @param  Builder<Obligation>  $obligations
     * @param  Closure(Builder<Instalment>): void  $dateFilter
     */
    private function whereNextUnpaidInstalment(Builder $obligations, Closure $dateFilter): void
    {
        $obligations->whereHas('instalments', function (Builder $instalments) use ($dateFilter): void {
            $instalments
                ->whereColumn('paid_minor', '<', 'amount_minor');
            $dateFilter($instalments);
            $instalments->whereNotExists(function (QueryBuilder $earlier): void {
                $earlier->selectRaw('1')
                    ->from('instalments as earlier_instalments')
                    ->whereColumn('earlier_instalments.obligation_id', 'instalments.obligation_id')
                    ->whereColumn('earlier_instalments.sequence', '<', 'instalments.sequence')
                    ->whereColumn('earlier_instalments.paid_minor', '<', 'earlier_instalments.amount_minor');
            });
        });
    }
}

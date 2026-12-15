<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Plans;

use App\Features\PromiseTracker\Actions\Data\AddBudgetIncomeData;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\BudgetIncomeEvent;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SubmissionKeys;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class AddBudgetIncome
{
    public function __construct(private readonly ProfileAccess $profileAccess, private readonly SubmissionKeys $submissions) {}

    public function handle(User $user, BudgetPeriod $period, AddBudgetIncomeData $data, ?string $submissionKey = null): BudgetIncomeEvent
    {
        $period->loadMissing('profile');
        if (! $this->profileAccess->can($user, $period->profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $period, $data, $submissionKey): BudgetIncomeEvent {
            $profile = FinancialProfile::query()->whereKey($period->profile_id)->lockForUpdate()->firstOrFail();
            $lockedPeriod = BudgetPeriod::query()->where('profile_id', $profile->getKey())->whereKey($period->getKey())->lockForUpdate()->firstOrFail();
            if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                throw new AuthorizationException;
            }

            return $this->submissions->run(
                $user,
                $profile,
                'budget.income.add',
                $submissionKey,
                [
                    'budget_period_id' => (string) $lockedPeriod->getKey(),
                    'occurred_on' => $data->occurredOn,
                    'amount_minor' => $data->amountMinor,
                    'currency' => $lockedPeriod->currency,
                    'label' => $data->label,
                ],
                function () use ($lockedPeriod, $data): BudgetIncomeEvent {
                    if ($data->occurredOn < $lockedPeriod->starts_on->toDateString() || $data->occurredOn > $lockedPeriod->ends_on->toDateString()) {
                        throw ValidationException::withMessages(['occurredOn' => __('plans.income_date_within_period')]);
                    }

                    return $lockedPeriod->incomeEvents()->create([
                        'occurred_on' => $data->occurredOn,
                        'amount_minor' => $data->amountMinor,
                        'currency' => $lockedPeriod->currency,
                        'label' => $data->label,
                    ]);
                },
                fn (BudgetIncomeEvent $event): array => ['budget_income_event_id' => (string) $event->getKey()],
                function (array $stored) use ($user, $profile, $lockedPeriod): BudgetIncomeEvent {
                    if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                        throw new AuthorizationException;
                    }

                    return BudgetIncomeEvent::query()
                        ->where('budget_period_id', $lockedPeriod->getKey())
                        ->whereKey($stored['budget_income_event_id'])
                        ->firstOrFail();
                },
            );
        });
    }
}

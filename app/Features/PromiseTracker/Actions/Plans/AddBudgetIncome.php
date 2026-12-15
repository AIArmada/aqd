<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Plans;

use App\Features\PromiseTracker\Actions\Data\AddBudgetIncomeData;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\BudgetIncomeEvent;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class AddBudgetIncome
{
    public function __construct(private readonly ProfileAccess $profileAccess) {}

    public function handle(User $user, BudgetPeriod $period, AddBudgetIncomeData $data): BudgetIncomeEvent
    {
        $period->loadMissing('profile');
        if (! $this->profileAccess->can($user, $period->profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $period, $data): BudgetIncomeEvent {
            $profile = FinancialProfile::query()->whereKey($period->profile_id)->lockForUpdate()->firstOrFail();
            $period = BudgetPeriod::query()->where('profile_id', $profile->getKey())->whereKey($period->getKey())->lockForUpdate()->firstOrFail();
            if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                throw new AuthorizationException;
            }

            if ($data->occurredOn < $period->starts_on->toDateString() || $data->occurredOn > $period->ends_on->toDateString()) {
                throw ValidationException::withMessages(['occurredOn' => __('plans.income_date_within_period')]);
            }

            return $period->incomeEvents()->create([
                'occurred_on' => $data->occurredOn,
                'amount_minor' => $data->amountMinor,
                'currency' => $period->currency,
                'label' => $data->label,
            ]);
        });
    }
}

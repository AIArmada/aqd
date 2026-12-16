<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Plans;

use App\Features\Aqd\Domain\Enums\MemberRole;
use App\Features\Aqd\Models\BudgetIncomeEvent;
use App\Features\Aqd\Models\BudgetPeriod;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class RemoveBudgetIncome
{
    public function __construct(private readonly ProfileAccess $profileAccess) {}

    public function handle(User $user, BudgetPeriod $period, BudgetIncomeEvent $income): void
    {
        $period->loadMissing('profile');
        if (! $this->profileAccess->can($user, $period->profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($user, $period, $income): void {
            $profile = FinancialProfile::query()->whereKey($period->profile_id)->lockForUpdate()->firstOrFail();
            $locked = BudgetIncomeEvent::query()
                ->where('budget_period_id', $period->getKey())
                ->whereKey($income->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                throw new AuthorizationException;
            }

            $locked->delete();
        });
    }
}

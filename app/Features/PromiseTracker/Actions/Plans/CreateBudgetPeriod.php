<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Plans;

use App\Features\PromiseTracker\Actions\Data\CreateBudgetPeriodData;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class CreateBudgetPeriod
{
    public function __construct(private readonly ProfileAccess $profileAccess) {}

    public function handle(User $user, FinancialProfile $profile, CreateBudgetPeriodData $data): BudgetPeriod
    {
        if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $profile, $data): BudgetPeriod {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                throw new AuthorizationException;
            }

            $startsOn = Carbon::parse($data->startsOn)->toDateString();
            $endsOn = Carbon::parse($data->endsOn)->toDateString();
            if ($profile->budgetPeriods()->where('starts_on', $startsOn)->where('ends_on', $endsOn)->exists()) {
                throw ValidationException::withMessages(['startsOn' => __('plans.duplicate_period')]);
            }

            return $profile->budgetPeriods()->create([
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'income_minor' => $data->incomeMinor,
                'essential_minor' => $data->essentialMinor,
                'reserve_minor' => $data->reserveMinor,
                'currency' => $data->currency,
            ]);
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Widgets;

use App\Features\PromiseTracker\Domain\Enums\SupportAccessGrantStatus;
use App\Features\PromiseTracker\Domain\Enums\SupportCaseStatus;
use App\Features\PromiseTracker\Models\SupportAccessGrant;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Gate;

class SupportOverview extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        $actor = Filament::auth()->user();

        return $actor instanceof User
            && Gate::forUser($actor)->allows('viewAny', SupportCase::class)
            && Gate::forUser($actor)->allows('viewAny', SupportAccessGrant::class);
    }

    protected function getStats(): array
    {
        abort_unless(static::canView(), 403);

        return [
            Stat::make(__('staff.open_cases'), SupportCase::query()->where('status', SupportCaseStatus::Open->value)->count()),
            Stat::make(__('staff.pending_access_requests'), SupportAccessGrant::query()->where('status', SupportAccessGrantStatus::Pending->value)->count()),
            Stat::make(__('staff.expiring_grants'), SupportAccessGrant::query()
                ->where('status', SupportAccessGrantStatus::Approved->value)
                ->whereNull('revoked_at')
                ->where('starts_at', '<=', now())
                ->where('expires_at', '>', now())
                ->where('expires_at', '<=', now()->addMinutes(15))
                ->whereHas('supportCase', fn ($query) => $query->where('status', SupportCaseStatus::Open->value))
                ->count()),
        ];
    }
}

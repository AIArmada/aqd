<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Today;

use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Queries\DueDateQuery;
use App\Features\PromiseTracker\Domain\Queries\ProfileTotals;
use App\Features\PromiseTracker\Domain\Queries\RecordAttentionQuery;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

final class Index extends Component
{
    public FinancialProfile $profile;

    public bool $showBalances = false;

    public function mount(FinancialProfile $profile): void
    {
        $this->profile = $profile;
    }

    public function render(ProfileAccess $access, RecordVisibilityQuery $visibility, ProfileTotals $totals, DueDateQuery $dates, RecordAttentionQuery $attention): View
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless($access->can($user, $this->profile, [MemberRole::Owner, MemberRole::Editor, MemberRole::Viewer]), 404);

        $records = $visibility->forProfile($this->profile, $user)->where('is_archived', false);
        $today = today($this->profile->timezone)->toDateString();
        $period = $this->profile->budgetPeriods()
            ->where('starts_on', '<=', $today)
            ->where('ends_on', '>=', $today)
            ->latest('starts_on')
            ->latest('id')
            ->first();

        return view('livewire.today.index', [
            'totals' => $this->showBalances ? $totals->forRecordsWithStatus($this->profile, (clone $records)->select('records.id')) : null,
            'attentionGroups' => collect([
                'overdue' => $dates->orderByAttentionDate($dates->overdue(clone $records, $this->profile), $this->profile)->limit(5)->get(),
                'disputed' => (clone $records)->whereHas('obligations', fn (Builder $query): Builder => $query->where('status', ObligationStatus::Disputed->value))->oldest('created_at')->oldest('id')->limit(5)->get(),
                'proposed' => $attention->proposedMovements(clone $records)->oldest('created_at')->oldest('id')->limit(5)->get(),
                'due-soon' => $dates->orderByAttentionDate($dates->dueSoon(clone $records, $this->profile), $this->profile, includeReminders: true)->limit(5)->get(),
                'returns' => $attention->openReturns(clone $records)->oldest('created_at')->oldest('id')->limit(5)->get(),
                'instalments' => $attention->unpaidInstalments(clone $records)->oldest('created_at')->oldest('id')->limit(5)->get(),
            ])->filter(fn ($items): bool => $items->isNotEmpty()),
            'calendar' => $dates->upcomingCalendar(clone $records, $this->profile, 14),
            'pendingImports' => ImportRow::query()->where('status', ImportRowStatus::Pending->value)
                ->whereHas('batch', fn (Builder $batches): Builder => $batches->where('profile_id', $this->profile->getKey())->where('created_by', $user->getKey()))
                ->count(),
            'period' => $period,
        ])->layout('layouts.app', ['title' => __('today.title')]);
    }
}

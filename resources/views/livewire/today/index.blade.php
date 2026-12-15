<div class="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6 pb-24 lg:pb-0">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <div class="app-eyebrow">{{ $profile->name }}</div>
            <flux:heading size="xl" class="mt-2 text-3xl tracking-tight">{{ __('today.title') }}</flux:heading>
            <flux:text class="mt-2">{{ __('today.intro') }}</flux:text>
        </div>
        @can('createObligation', $profile)
            <flux:button :href="route('promises.create', $profile)" wire:navigate variant="primary" icon="plus">{{ __('promises.new') }}</flux:button>
        @endcan
    </div>

    <section class="app-card space-y-5 rounded-2xl p-5">
        <flux:heading size="lg">{{ __('today.attention') }}</flux:heading>
        @foreach ($attentionGroups as $filter => $items)
            <div wire:key="attention-{{ $filter }}" class="space-y-2">
                <div class="flex items-center justify-between gap-3">
                    <flux:heading>{{ __('promises.filters.'.$filter) }}</flux:heading>
                    <a class="text-sm font-medium underline" href="{{ route('promises.index', ['profile' => $profile, 'statusFilter' => $filter]) }}" wire:navigate>{{ __('today.view_all') }}</a>
                </div>
                @foreach ($items as $record)
                    <a wire:key="attention-{{ $filter }}-{{ $record->getKey() }}" href="{{ route('promises.show', [$profile, $record]) }}" wire:navigate class="block rounded-xl border border-zinc-200 px-4 py-3 font-medium hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-900">{{ $record->title }}</a>
                @endforeach
            </div>
        @endforeach
        @if ($attentionGroups->isEmpty() && $pendingImports === 0)
            <flux:text>{{ __('today.nothing_to_review') }}</flux:text>
        @endif
        @if ($pendingImports > 0)
            <div class="space-y-2">
                <flux:heading>{{ __('today.statement_proposals') }}</flux:heading>
                <a href="{{ route('imports.index', $profile) }}" wire:navigate class="block rounded-xl border border-zinc-200 px-4 py-3 font-medium hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-900">{{ trans_choice('today.pending_imports', $pendingImports) }}</a>
            </div>
        @endif
    </section>

    @if ($calendar !== [])
        <section class="app-card space-y-3 rounded-2xl p-5" aria-label="{{ __('today.upcoming') }}">
            <flux:heading size="lg">{{ __('today.upcoming') }}</flux:heading>
            <flux:text>{{ __('today.upcoming_note') }}</flux:text>
            <div class="space-y-2">
                @foreach (array_slice($calendar, 0, 10) as $entry)
                    <a wire:key="calendar-{{ $entry['obligation_id'] }}" href="{{ route('promises.show', [$profile, $entry['record_id']]) }}" wire:navigate class="flex items-center justify-between gap-3 rounded-xl border border-zinc-200 px-4 py-3 font-medium hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-900">
                        <span>{{ $entry['title'] }}</span>
                        <span class="text-sm text-zinc-500">{{ $entry['date'] }}</span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @can('createObligation', $profile)
        <section class="app-card space-y-3 rounded-2xl p-5">
            <flux:heading size="lg">{{ __('today.goals') }}</flux:heading>
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach ([
                    ['label' => __('today.goal_owe'), 'direction' => 'payable', 'subjectType' => 'money', 'visibility' => 'private'],
                    ['label' => __('today.goal_owed'), 'direction' => 'receivable', 'subjectType' => 'money', 'visibility' => 'private'],
                    ['label' => __('today.goal_items'), 'direction' => 'payable', 'subjectType' => 'quantity', 'visibility' => 'private'],
                    ['label' => __('today.goal_commitments'), 'direction' => 'payable', 'subjectType' => 'commitment', 'visibility' => 'private'],
                    ['label' => __('today.goal_shared'), 'direction' => 'payable', 'subjectType' => 'money', 'visibility' => 'shared'],
                ] as $goal)
                    <a href="{{ route('promises.create', ['profile' => $profile, 'direction' => $goal['direction'], 'subjectType' => $goal['subjectType'], 'visibility' => $goal['visibility']]) }}" wire:navigate class="rounded-xl border border-zinc-200 p-3 font-medium hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-900">{{ $goal['label'] }}</a>
                @endforeach
                @can('manageMembers', $profile)
                    <a href="{{ route('members.index', $profile) }}" wire:navigate class="rounded-xl border border-zinc-200 p-3 font-medium hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-900">{{ __('today.goal_family') }}</a>
                @endcan
            </div>
        </section>
    @endcan

    <section class="space-y-3" aria-label="{{ __('today.balances') }}">
        <div class="flex items-center justify-between gap-3">
            <flux:heading size="lg">{{ __('today.balances') }}</flux:heading>
            <flux:button wire:click="$toggle('showBalances')" wire:loading.attr="disabled" variant="ghost" :aria-pressed="$showBalances ? 'true' : 'false'">{{ $showBalances ? __('today.hide_balances') : __('today.show_balances') }}</flux:button>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach (['to_pay', 'to_receive'] as $bucket)
                <div class="app-card rounded-2xl p-5">
                    <flux:text>{{ __('promises.'.$bucket) }}</flux:text>
                    <div class="mt-3 space-y-1 text-2xl font-semibold tracking-tight">
                        @if ($totals === null)
                            <span aria-label="{{ __('today.hidden') }}">••••</span>
                        @else
                            @forelse ($totals['all'][$bucket] as $currency => $amount)
                                <div>{{ \App\Features\PromiseTracker\Domain\Money\Money::display($amount, $currency) }}</div>
                            @empty
                                <div>—</div>
                            @endforelse
                        @endif
                    </div>
                    @if ($totals !== null)
                        @foreach (['disputed', 'paused'] as $status)
                            @if ($totals[$status][$bucket] !== [])
                                <div class="mt-3 space-y-1 border-t border-zinc-200 pt-3 text-sm dark:border-zinc-700">
                                    <flux:text>{{ $status === 'disputed' ? __('today.included_disputed') : __('today.included_paused') }}</flux:text>
                                    @foreach ($totals[$status][$bucket] as $currency => $amount)
                                        <div>{{ \App\Features\PromiseTracker\Domain\Money\Money::display($amount, $currency) }}</div>
                                    @endforeach
                                </div>
                            @endif
                        @endforeach
                    @endif
                </div>
            @endforeach
        </div>
        <flux:text>{{ __('today.receivables_note') }}</flux:text>
        @if ($totals !== null)
            <flux:text>{{ __('today.balance_status_note') }}</flux:text>
        @endif
    </section>

    <section class="app-card space-y-3 rounded-2xl p-5">
        <flux:heading size="lg">{{ __('today.capacity') }}</flux:heading>
        @if ($period)
            <div class="text-xl font-semibold">
                @if ($showBalances)
                    {{ \App\Features\PromiseTracker\Domain\Money\Money::display($period->capacity(), $period->currency) }}
                @else
                    <span aria-label="{{ __('today.hidden') }}">••••</span>
                @endif
            </div>
            <flux:text>{{ $period->starts_on->format('d M Y') }} – {{ $period->ends_on->format('d M Y') }}</flux:text>
            <flux:text>{{ __('today.capacity_note') }}</flux:text>
            <flux:button :href="route('plans.show', [$profile, $period])" wire:navigate variant="ghost">{{ __('today.open_plan') }}</flux:button>
        @else
            <flux:text>{{ __('today.no_plan') }}</flux:text>
            <flux:button :href="route('plans.index', $profile)" wire:navigate variant="ghost">{{ __('app.plans') }}</flux:button>
        @endif
    </section>

    <div class="flex flex-wrap gap-3">
        <flux:button :href="route('promises.index', $profile)" wire:navigate variant="ghost">{{ __('promises.title') }}</flux:button>
        <flux:button :href="route('people.index', $profile)" wire:navigate variant="ghost">{{ __('app.people') }}</flux:button>
        <flux:button :href="route('help.promise-support')" wire:navigate variant="ghost">{{ __('app.help') }}</flux:button>
    </div>
</div>

<div class="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6">
    <div>
        <a href="{{ route('plans.index', $profile) }}" wire:navigate class="text-sm text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">{{ __('plans.back') }}</a>
        <div class="app-eyebrow mt-6">{{ $profile->name }}</div>
        <flux:heading size="xl" class="mt-2 text-3xl tracking-tight">{{ __('plans.repayment_plan') }}</flux:heading>
        <flux:text class="mt-2">{{ $period->starts_on->format('d M Y') }} – {{ $period->ends_on->format('d M Y') }} · {{ $period->currency }}</flux:text>
    </div>

    <div class="grid gap-4 sm:grid-cols-4">
        <div class="app-metric app-metric-primary rounded-2xl p-5"><flux:text>{{ __('plans.income') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($period->income_minor, $period->currency) }}</div></div>
        <div class="app-metric rounded-2xl p-5"><flux:text>{{ __('plans.essentials') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($period->essential_minor, $period->currency) }}</div></div>
        <div class="app-metric rounded-2xl p-5"><flux:text>{{ __('plans.reserve') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($period->reserve_minor, $period->currency) }}</div></div>
        <div class="app-metric app-metric-secondary rounded-2xl p-5"><flux:text>{{ __('plans.capacity') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($period->capacity(), $period->currency) }}</div></div>
    </div>

    @if ($recovery['in_recovery'])
        <section role="alert" class="rounded-2xl border border-amber-200 bg-amber-50 p-5 text-amber-950 dark:border-amber-900/60 dark:bg-amber-950/20 dark:text-amber-100">
            <flux:heading size="lg">{{ __('plans.recovery_title') }}</flux:heading>
            <flux:text class="mt-1">{{ __('plans.recovery_intro') }}</flux:text>
            <div class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
                <div><span class="font-semibold">{{ __('plans.required_minimums') }}:</span> {{ \App\Features\PromiseTracker\Domain\Money\Money::display($recovery['required_minimums_minor'], $period->currency) }}</div>
                <div><span class="font-semibold">{{ __('plans.shortfall_amount') }}:</span> {{ \App\Features\PromiseTracker\Domain\Money\Money::display($recovery['shortfall_minor'], $period->currency) }}</div>
                <div><span class="font-semibold">{{ __('plans.shortfall_on') }}:</span> {{ $recovery['first_shortfall_on'] ?? '—' }}</div>
            </div>
            <ul class="mt-3 list-disc space-y-1 ps-5 text-sm">
                @foreach ($recovery['actions'] as $action)
                    <li>{{ __($action) }}</li>
                @endforeach
            </ul>
            @if (session('proposal-prepared'))
                <div role="status" class="mt-3 rounded-xl bg-emerald-100 px-4 py-3 text-sm font-medium text-emerald-950">{{ __('plans.proposal_prepared') }}</div>
            @endif
            @if ($shortfallObligations->isNotEmpty())
                <div class="mt-4 space-y-2">
                    <flux:heading size="sm">{{ __('plans.prepare_pause_title') }}</flux:heading>
                    <flux:text class="text-sm">{{ __('plans.prepare_pause_note') }}</flux:text>
                    @foreach ($shortfallObligations as $shortfallObligation)
                        <div wire:key="shortfall-{{ $shortfallObligation->getKey() }}" class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-white/70 px-4 py-3 dark:bg-zinc-900/60">
                            <span class="text-sm font-medium">{{ $shortfallObligation->record->title ?? $shortfallObligation->title }}</span>
                            @can('createObligation', $profile)
                                <flux:button type="button" wire:click="preparePauseProposal('{{ $shortfallObligation->getKey() }}')" wire:loading.attr="disabled" variant="primary" size="sm">{{ __('plans.prepare_pause_button') }}</flux:button>
                            @endcan
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    <section class="app-card overflow-hidden rounded-2xl">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200/80 px-5 py-5 dark:border-zinc-700/80">
            <div><flux:heading size="lg">{{ __('plans.suggested_allocations') }}</flux:heading><flux:text class="mt-1">{{ __('plans.advice_only') }}</flux:text></div>
            @can('createObligation', $profile)
                <div class="flex flex-wrap items-end gap-3">
                    <flux:select wire:model.live="strategy" :label="__('plans.strategy')">
                        @foreach ($strategies as $planStrategy)
                            <flux:select.option value="{{ $planStrategy->value }}">{{ __('plans.strategies.'.$planStrategy->value) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:button wire:click="generate" variant="primary" wire:loading.attr="disabled">{{ __('plans.generate') }}</flux:button>
                </div>
            @endcan
        </div>
        @if (session('plan-generated'))
            <div role="status" class="px-5 py-3 text-sm text-emerald-700 dark:text-emerald-300">{{ __('plans.generated') }}</div>
        @endif
        @if ($planInfeasible)
            <div role="status" class="px-5 py-3 text-sm font-semibold text-red-700 dark:text-red-300">{{ __('plans.plan_infeasible') }}</div>
        @endif
        <flux:error name="strategy" />
        <div class="divide-y divide-zinc-200/80 dark:divide-zinc-700/80">
            @forelse ($plan?->allocations ?? [] as $allocation)
                @php($line = $progress[$allocation->id] ?? ['planned_minor' => $allocation->planned_minor, 'paid_minor' => 0])
                <div class="flex flex-col gap-2 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div><div class="font-medium">{{ $allocation->obligation->title }}</div><div class="text-sm text-zinc-500">{{ __('plans.planned') }} {{ \App\Features\PromiseTracker\Domain\Money\Money::display($line['planned_minor'], $period->currency) }}</div></div>
                    <div class="text-sm font-semibold text-emerald-700">{{ __('plans.paid') }} {{ \App\Features\PromiseTracker\Domain\Money\Money::display($line['paid_minor'], $period->currency) }}</div>
                </div>
            @empty
                <div class="px-5 py-10 text-sm text-zinc-500">{{ __('plans.generate_prompt') }}</div>
            @endforelse
        </div>
    </section>

    <section class="app-card rounded-2xl p-5 sm:p-7">
        <div>
            <flux:heading size="lg">{{ __('plans.promise_free_projection') }}</flux:heading>
            <flux:text class="mt-1">{{ __('plans.projection_intro') }}</flux:text>
        </div>
        <div class="mt-5 grid gap-4 sm:grid-cols-3">
            <div class="app-metric rounded-xl p-4"><flux:text>{{ __('plans.estimated_time') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ $projection['months_to_free'] === null ? __('plans.beyond_horizon') : $projection['months_to_free'].' '.__('plans.months') }}</div></div>
            <div class="app-metric rounded-xl p-4"><flux:text>{{ $projection['months_to_free'] === null ? __('plans.horizon_charges') : __('plans.estimated_charges') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($projection['total_estimated_charges_minor'], $period->currency) }}</div></div>
            <div class="app-metric rounded-xl p-4"><flux:text>{{ __('plans.with_extra') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ $projection['extra_months_to_free'] === null ? __('plans.beyond_horizon') : $projection['extra_months_to_free'].' '.__('plans.months') }}</div>@if ($projection['months_earlier'] !== null && $projection['charges_saved_minor'] !== null)<div class="mt-1 text-xs text-zinc-500">{{ __('plans.months_earlier', ['months' => $projection['months_earlier'], 'amount' => \App\Features\PromiseTracker\Domain\Money\Money::display($projection['charges_saved_minor'], $period->currency)]) }}</div>@endif</div>
        </div>
        @if ($projection['collect_first'] !== [])
            <div class="mt-5 rounded-xl bg-cyan-50 p-4 text-sm text-cyan-950 dark:bg-cyan-950/30 dark:text-cyan-100">
                <div class="font-semibold">{{ __('plans.collect_first') }}</div>
                <div class="mt-1">{{ __('plans.collect_first_intro') }}</div>
                <ul class="mt-2 space-y-1">
                    @foreach ($projection['collect_first'] as $receivable)
                        <li>{{ $receivable['title'] }}{{ $receivable['party'] !== '' ? ' · '.$receivable['party'] : '' }} — {{ \App\Features\PromiseTracker\Domain\Money\Money::display($receivable['amount_minor'], $receivable['currency']) }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>

    <section class="app-card overflow-hidden rounded-2xl">
        <div class="border-b border-zinc-200/80 px-5 py-5 dark:border-zinc-700/80">
            <flux:heading size="lg">{{ __('plans.income_events') }}</flux:heading>
            <flux:text class="mt-1">{{ __('plans.income_events_intro') }}</flux:text>
        </div>
        <div class="divide-y divide-zinc-200/80 dark:divide-zinc-700/80">
            @forelse ($incomeEvents as $incomeEvent)
                <div class="flex flex-col gap-2 px-5 py-4 text-sm sm:flex-row sm:items-center sm:justify-between">
                    <div><span class="font-medium">{{ $incomeEvent->occurred_on->format('d M Y') }}</span>{{ $incomeEvent->label !== null ? ' · '.$incomeEvent->label : '' }}</div>
                    <div class="flex items-center gap-3">
                        <span class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($incomeEvent->amount_minor, $incomeEvent->currency) }}</span>
                        @can('createObligation', $profile)
                            <button type="button" wire:click="removeIncome('{{ $incomeEvent->id }}')" wire:loading.attr="disabled" class="text-red-700 hover:underline">{{ __('plans.remove_income') }}</button>
                        @endcan
                    </div>
                </div>
            @empty
                <div class="px-5 py-6 text-sm text-zinc-500">{{ __('plans.no_income_events') }}</div>
            @endforelse
        </div>
        @can('createObligation', $profile)
            <form wire:submit="addIncome" class="grid gap-3 border-t border-zinc-200/80 px-5 py-5 sm:grid-cols-4 dark:border-zinc-700/80">
                <flux:input wire:model="incomeDate" type="date" :label="__('plans.income_date')" required />
                <flux:input wire:model="incomeAmount" type="text" inputmode="decimal" :label="__('plans.income_amount')" required />
                <flux:input wire:model="incomeLabel" type="text" :label="__('plans.income_label')" />
                <div class="flex items-end"><flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('plans.add_income') }}</flux:button></div>
                <div class="sm:col-span-4">
                    <flux:error name="occurredOn" />
                    <flux:error name="amount" />
                    <flux:error name="label" />
                </div>
            </form>
        @endcan
    </section>

    <section class="app-card rounded-2xl p-5 sm:p-7">
        <div>
            <flux:heading size="lg">{{ __('plans.cash_flow') }}</flux:heading>
            <flux:text class="mt-1">{{ __('plans.forecast_intro') }}</flux:text>
        </div>
        <div class="mt-5 grid gap-3 sm:grid-cols-2">
            <flux:input wire:model.live="startingCash" type="text" inputmode="decimal" :label="__('plans.starting_cash')" />
            <div class="flex items-end text-sm font-semibold {{ $cashFlow['feasible'] ? 'text-emerald-700' : 'text-red-700' }}">{{ $cashFlow['feasible'] ? __('plans.forecast_feasible') : __('plans.forecast_infeasible') }}</div>
        </div>
        <div class="mt-5 grid gap-4 sm:grid-cols-3">
            <div class="app-metric rounded-xl p-4"><flux:text>{{ __('plans.minimum_balance') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($cashFlow['minimum_balance_minor'], $cashFlow['currency']) }}</div></div>
            <div class="app-metric rounded-xl p-4"><flux:text>{{ __('plans.shortfall_on') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ $cashFlow['first_shortfall_on'] ?? '—' }}</div></div>
            <div class="app-metric rounded-xl p-4"><flux:text>{{ __('plans.shortfalls') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ count($cashFlow['shortfall_dates']) }}</div></div>
        </div>
        @php($activeDays = array_values(array_filter($cashFlow['days'], static fn (array $day): bool => $day['income_minor'] > 0 || $day['required_minor'] > 0 || $day['shortfall'])))
        @if ($activeDays === [])
            <div class="mt-5 text-sm text-zinc-500">{{ __('plans.no_activity_days') }}</div>
        @else
            <div class="mt-5 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-zinc-500"><th class="py-2 pe-4 font-medium">{{ __('plans.day_date') }}</th><th class="py-2 pe-4 text-right font-medium">{{ __('plans.day_income') }}</th><th class="py-2 pe-4 text-right font-medium">{{ __('plans.day_required') }}</th><th class="py-2 text-right font-medium">{{ __('plans.day_balance') }}</th></tr></thead>
                    <tbody class="divide-y divide-zinc-200/80 dark:divide-zinc-700/80">
                        @foreach ($activeDays as $day)
                            <tr class="{{ $day['shortfall'] ? 'font-semibold text-red-700' : '' }}">
                                <td class="py-2 pe-4">{{ $day['date'] }}</td>
                                <td class="py-2 pe-4 text-right">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($day['income_minor'], $cashFlow['currency']) }}</td>
                                <td class="py-2 pe-4 text-right">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($day['required_minor'], $cashFlow['currency']) }}</td>
                                <td class="py-2 text-right">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($day['balance_minor'], $cashFlow['currency']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <dl class="mt-5 grid gap-3 text-sm sm:grid-cols-2">
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.undated_commitments') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($cashFlow['undated_commitments_minor'], $cashFlow['currency']) }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.beyond_horizon') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($cashFlow['beyond_horizon_minor'], $cashFlow['currency']) }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.paused_amount') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($cashFlow['paused_minor'], $cashFlow['currency']) }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.disputed_amount') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($cashFlow['disputed_minor'], $cashFlow['currency']) }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.expected_receivables') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($cashFlow['expected_receivables_minor'], $cashFlow['currency']) }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.proposed_receivables') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($cashFlow['proposed_receivables_minor'], $cashFlow['currency']) }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.contingent_exposure') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($cashFlow['contingent_exposure_minor'], $cashFlow['currency']) }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.conditional_exposure') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($cashFlow['conditional_exposure_minor'], $cashFlow['currency']) }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.recurring_commitments') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($cashFlow['recurring_commitments_minor'], $cashFlow['currency']) }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.contractual_minimums') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($cashFlow['contractual_minimums_minor'], $cashFlow['currency']) }}</dd></div>
        </dl>
        @if ($cashFlow['other_currency_commitments'] !== [])
            <div class="mt-4 text-sm"><span class="font-semibold">{{ __('plans.other_currencies') }}:</span>
                @foreach ($cashFlow['other_currency_commitments'] as $otherCurrency => $otherMinor)
                    <span class="ms-2">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($otherMinor, $otherCurrency) }}</span>
                @endforeach
            </div>
        @endif
        <div class="mt-5 text-sm"><span class="font-semibold">{{ __('plans.assumptions') }}:</span>
            <ul class="mt-2 list-disc space-y-1 ps-5 text-zinc-600 dark:text-zinc-300">
                @foreach ($cashFlow['assumptions'] as $assumption)
                    <li>{{ __($assumption) }}</li>
                @endforeach
            </ul>
        </div>
    </section>

    <section class="app-card rounded-2xl p-5 sm:p-7">
        <div>
            <flux:heading size="lg">{{ __('plans.scenarios') }}</flux:heading>
            <flux:text class="mt-1">{{ __('plans.scenario_intro') }}</flux:text>
        </div>
        <div class="mt-5 grid gap-3 sm:grid-cols-3">
            <flux:input wire:model.live="extraIncome" type="text" inputmode="decimal" :label="__('plans.extra_income')" />
            <flux:input wire:model.live="incomeReduction" type="text" inputmode="decimal" :label="__('plans.income_reduction')" />
            <label class="flex items-end gap-2 pb-2 text-sm"><input type="checkbox" wire:model.live="includeReceipts" class="h-4 w-4" /> {{ __('plans.include_receipts') }}</label>
        </div>
        <div class="mt-5 overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-zinc-500"><th class="py-2 pe-4 font-medium">{{ __('plans.strategy') }}</th><th class="py-2 pe-4 font-medium">{{ __('plans.payoff_order') }}</th><th class="py-2 pe-4 text-right font-medium">{{ __('plans.months_to_free') }}</th><th class="py-2 text-right font-medium">{{ __('plans.estimated_charges') }}</th></tr></thead>
                <tbody class="divide-y divide-zinc-200/80 dark:divide-zinc-700/80">
                    @foreach ($comparison['strategies'] as $strategyRow)
                        <tr>
                            <td class="py-2 pe-4 font-medium">{{ __('plans.strategies.'.$strategyRow['strategy']) }}</td>
                            <td class="py-2 pe-4 text-zinc-600 dark:text-zinc-300">{{ collect($strategyRow['payoff_order'])->map(static fn (array $entry): string => $entry['title'])->implode(' → ') }}</td>
                            <td class="py-2 pe-4 text-right">{{ $strategyRow['months_to_free'] ?? __('plans.beyond_horizon') }}</td>
                            <td class="py-2 text-right">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($strategyRow['total_estimated_charges_minor'], $period->currency) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-5 overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-zinc-500"><th class="py-2 pe-4 font-medium">{{ __('plans.scenario_variant') }}</th><th class="py-2 pe-4 font-medium">{{ __('plans.feasible') }}</th><th class="py-2 pe-4 text-right font-medium">{{ __('plans.minimum_balance') }}</th><th class="py-2 text-right font-medium">{{ __('plans.shortfall_on') }}</th></tr></thead>
                <tbody class="divide-y divide-zinc-200/80 dark:divide-zinc-700/80">
                    @foreach ($comparison['variants'] as $variant)
                        <tr>
                            <td class="py-2 pe-4 font-medium">{{ match ($variant['key']) { 'with_receipts' => __('plans.variant_with_receipts'), 'with_extra_income' => __('plans.variant_with_extra_income'), 'with_reduced_income' => __('plans.variant_with_reduced_income'), default => __('plans.variant_base') } }}</td>
                            <td class="py-2 pe-4 {{ $variant['feasible'] ? 'text-emerald-700' : 'text-red-700' }}">{{ $variant['feasible'] ? __('plans.feasible') : __('plans.infeasible') }}</td>
                            <td class="py-2 pe-4 text-right">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($variant['minimum_balance_minor'], $period->currency) }}</td>
                            <td class="py-2 text-right">{{ $variant['first_shortfall_on'] ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="app-card rounded-2xl p-5 sm:p-7">
        <div>
            <flux:heading size="lg">{{ __('plans.prelending_title') }}</flux:heading>
            <flux:text class="mt-1">{{ __('plans.prelending_intro') }}</flux:text>
        </div>
        <div class="mt-5 grid gap-3 sm:grid-cols-3">
            <flux:input wire:model.live="liquidCash" type="text" inputmode="decimal" :label="__('plans.liquid_cash')" />
            <flux:input wire:model.live="proposedAmount" type="text" inputmode="decimal" :label="__('plans.proposed_amount')" />
            <flux:input wire:model.live="horizonDays" type="text" inputmode="numeric" :label="__('plans.horizon_days')" />
        </div>
        @if ($preLending !== null)
            <div class="mt-5 grid gap-4 sm:grid-cols-3">
                <div class="app-metric rounded-xl p-4"><flux:text>{{ __('plans.remaining_buffer') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($preLending['remaining_buffer_minor'], $preLending['currency']) }}</div></div>
                <div class="app-metric rounded-xl p-4"><flux:text>{{ __('plans.concentration') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ number_format($preLending['concentration_bps'] / 100, 2) }}%</div></div>
                <div class="app-metric rounded-xl p-4"><flux:text>{{ __('plans.current_exposure') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($preLending['exposure_minor'], $preLending['currency']) }}</div></div>
            </div>
            <div class="mt-4 text-sm font-semibold">{{ __($preLending['verdict']) }}</div>
            <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.beyond_horizon') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($preLending['beyond_horizon_minor'], $preLending['currency']) }}</dd></div>
                <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.prelending_contingent_exposure') }}</dt><dd class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($preLending['contingent_exposure_minor'], $preLending['currency']) }}</dd></div>
            </dl>
        @endif
    </section>

    <section class="app-card rounded-2xl p-5 sm:p-7">
        <div>
            <flux:heading size="lg">{{ __('plans.insights_title') }}</flux:heading>
            <flux:text class="mt-1">{{ __('plans.insights_intro') }}</flux:text>
        </div>
        <div class="mt-5 grid gap-4 sm:grid-cols-3">
            <div class="app-metric rounded-xl p-4"><flux:text>{{ __('plans.principal_paid') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($planInsights['principal_paid_minor'], $planInsights['currency']) }}</div></div>
            <div class="app-metric rounded-xl p-4"><flux:text>{{ __('plans.new_debts') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($planInsights['new_debts_minor'], $planInsights['currency']) }}</div></div>
            <div class="app-metric rounded-xl p-4"><flux:text>{{ __('plans.charges_incurred') }}</flux:text><div class="mt-2 text-xl font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($planInsights['charges_minor'], $planInsights['currency']) }}</div></div>
        </div>
        <dl class="mt-5 grid gap-3 text-sm sm:grid-cols-2">
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.stale_records') }}</dt><dd class="font-semibold">{{ $planInsights['stale_count'] }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.outstanding_proposals') }}</dt><dd class="font-semibold">{{ $planInsights['proposed_count'] }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.disputed_items') }}</dt><dd class="font-semibold">{{ $planInsights['disputed_count'] }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-zinc-500">{{ __('plans.last_checked') }}</dt><dd class="font-semibold">{{ $planInsights['last_checked_on'] }}</dd></div>
        </dl>
        <div class="mt-5 text-sm"><span class="font-semibold">{{ __('plans.upcoming_payments') }}:</span>
            @if ($planInsights['upcoming'] === [])
                <span class="text-zinc-500">—</span>
            @else
                <ul class="mt-2 space-y-1">
                    @foreach ($planInsights['upcoming'] as $upcoming)
                        <li>{{ $upcoming['due_on'] }} · {{ $upcoming['title'] }} — {{ \App\Features\PromiseTracker\Domain\Money\Money::display($upcoming['amount_minor'], $planInsights['currency']) }}{{ $upcoming['overdue'] ? ' ('.__('plans.overdue').')' : '' }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
</div>

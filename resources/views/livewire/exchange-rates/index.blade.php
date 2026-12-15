<div class="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6">
    <div>
        <a href="{{ route('promises.index', $profile) }}" wire:navigate class="text-sm text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">{{ __('promises.back_to_promises') }}</a>
        <div class="app-eyebrow mt-6">{{ $profile->name }}</div>
        <flux:heading size="xl" class="mt-2 text-3xl tracking-tight">{{ __('app.fx_title') }}</flux:heading>
        <flux:text class="mt-2">{{ __('app.fx_intro') }}</flux:text>
    </div>

    <section class="app-card space-y-4 rounded-2xl p-5 sm:p-7">
        <flux:select wire:model.live="target" :label="__('app.fx_target')">
            @foreach ($currencies as $currency)
                <option value="{{ $currency }}">{{ $currency }}</option>
            @endforeach
        </flux:select>
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach (['to_pay', 'to_receive'] as $bucket)
                <div class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <flux:heading>{{ $bucket === 'to_pay' ? __('app.fx_to_pay') : __('app.fx_to_receive') }}</flux:heading>
                    <div class="text-2xl font-semibold">
                        @if ($converted[$bucket]['amount_minor'] !== null)
                            {{ \App\Features\PromiseTracker\Domain\Money\Money::display($converted[$bucket]['amount_minor'], $converted['target_currency']) }}
                        @else
                            <span class="text-base">{{ __('app.fx_incomplete') }}</span>
                        @endif
                    </div>
                    @foreach ($converted[$bucket]['sources'] as $source => $position)
                        <div class="border-t border-zinc-200 pt-2 text-sm dark:border-zinc-700">
                            <div>{{ \App\Features\PromiseTracker\Domain\Money\Money::display($position['native_amount_minor'], $source) }} ({{ $source }})</div>
                            @if ($position['amount_minor'] !== null)
                                <div>{{ \App\Features\PromiseTracker\Domain\Money\Money::display($position['amount_minor'], $converted['target_currency']) }}</div>
                                @if ($position['source'] === null && $position['rated_on'] === null)
                                    <flux:text>{{ __('app.fx_same_currency') }}</flux:text>
                                @else
                                    <flux:text>{{ __('app.fx_rate_detail', ['rate' => $position['rate'], 'source' => $position['source'], 'date' => $position['rated_on']]) }} @if ($position['stale'] === true) · {{ __('app.fx_stale') }} @endif</flux:text>
                                @endif
                            @else
                                <flux:text>{{ __('app.fx_missing', ['from' => $source, 'to' => $converted['target_currency']]) }}</flux:text>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
    </section>

    @can('update', $profile)
        <section class="app-card rounded-2xl p-5 sm:p-7">
            <flux:heading size="lg">{{ __('app.fx_save_title') }}</flux:heading>
            <form wire:submit="saveRate" class="mt-5 grid gap-3 sm:grid-cols-2">
                <flux:select wire:model="rateFrom" :label="__('app.fx_from')">
                    @foreach ($currencies as $currency)
                        <option value="{{ $currency }}">{{ $currency }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="rateTo" :label="__('app.fx_target')">
                    @foreach ($currencies as $currency)
                        <option value="{{ $currency }}">{{ $currency }}</option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="rate" :label="__('app.fx_rate')" inputmode="decimal" required />
                <flux:input wire:model="ratedOn" type="date" :label="__('app.fx_date')" required />
                <flux:input wire:model="source" :label="__('app.fx_source')" required />
                <div class="space-y-2 sm:col-span-2">
                    <flux:error name="from" />
                    <flux:error name="to" />
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('app.fx_save') }}</flux:button>
                </div>
            </form>
        </section>
    @endcan

    <section class="app-card rounded-2xl p-5 sm:p-7">
        <flux:heading size="lg">{{ __('app.fx_saved') }}</flux:heading>
        <div class="mt-4 divide-y divide-zinc-100 dark:divide-zinc-800">
            @forelse ($rates as $savedRate)
                <div wire:key="exchange-rate-{{ $savedRate->id }}" class="flex flex-wrap items-center justify-between gap-2 py-3 text-sm">
                    <span class="font-medium">{{ $savedRate->from_currency }} → {{ $savedRate->to_currency }}</span>
                    <span>{{ $savedRate->rate }} · {{ $savedRate->rated_on->format('d M Y') }} · {{ $savedRate->source }}</span>
                </div>
            @empty
                <flux:text class="py-3 text-sm">{{ __('app.fx_empty') }}</flux:text>
            @endforelse
        </div>
    </section>
</div>

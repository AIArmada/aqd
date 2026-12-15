<div class="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-6">
    <div>
        <a href="{{ route('promises.index', $profile) }}" wire:navigate class="text-sm text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">{{ __('promises.back_to_promises') }}</a>
        <div class="app-eyebrow mt-6">{{ $profile->name }}</div>
        <flux:heading size="xl" class="mt-2 text-3xl tracking-tight">{{ __('app.profile_settings_title') }}</flux:heading>
        <flux:text class="mt-2">{{ __('app.profile_settings_intro') }}</flux:text>
    </div>

    @if (session('profile-settings-saved'))
        <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('profile-settings-saved') }}</div>
    @endif

    <section class="app-card rounded-2xl p-5 sm:p-7">
        <form wire:submit="save" class="space-y-5">
            <flux:input wire:model="name" :label="__('app.profile_name')" required />
            <flux:select wire:model="countryCode" :label="__('app.profile_country')" :description="__('app.profile_country_description')">
                <option value="">{{ __('app.country_unspecified') }}</option>
                @foreach ($countries as $countryCodeOption => $countryName)
                    <option value="{{ $countryCodeOption }}">{{ $countryName }}</option>
                @endforeach
            </flux:select>
            <flux:text>{{ __('app.profile_market_availability') }}</flux:text>
            <flux:select wire:model="timezone" :label="__('app.profile_timezone')" required>
                @foreach ($timezones as $timezoneOption)
                    <option value="{{ $timezoneOption }}">{{ $timezoneOption }}</option>
                @endforeach
            </flux:select>
            <label class="flex items-start gap-3 rounded-xl border border-zinc-200 px-4 py-3 dark:border-zinc-700">
                <input wire:model="interestFreeMode" type="checkbox" class="mt-1 rounded border-zinc-300 text-emerald-600" />
                <span>
                    <span class="block text-sm font-medium">{{ __('charges.guard.label') }}</span>
                    <span class="mt-1 block text-xs text-zinc-500">{{ __('charges.guard.disclaimer') }}</span>
                </span>
            </label>
            <label class="flex items-start gap-3 rounded-xl border border-zinc-200 px-4 py-3 dark:border-zinc-700">
                <input wire:model="showHijri" type="checkbox" class="mt-1 rounded border-zinc-300 text-emerald-600" />
                <span>
                    <span class="block text-sm font-medium">{{ __('app.show_hijri') }}</span>
                    <span class="mt-1 block text-xs text-zinc-500">{{ __('app.show_hijri_description') }}</span>
                </span>
            </label>
            <div class="rounded-xl bg-zinc-50 px-4 py-3 dark:bg-zinc-900">
                <flux:text class="font-medium">{{ __('app.profile_base_currency', ['currency' => $profile->base_currency]) }}</flux:text>
                <flux:text class="mt-1 text-sm">{{ __('app.profile_base_currency_read_only') }}</flux:text>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap gap-3 text-sm">
                    <a href="{{ route('profile-tokens.index', $profile) }}" wire:navigate class="font-semibold text-emerald-700 hover:text-emerald-900">{{ __('app.profile_api_tokens') }}</a>
                    <a href="{{ route('members.index', $profile) }}" wire:navigate class="font-semibold text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white">{{ __('app.members_title') }}</a>
                    <a href="{{ route('profile.exports.csv', $profile) }}" class="font-semibold text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white">{{ __('app.profile_export_csv') }}</a>
                    <a href="{{ route('profile.exports.json', $profile) }}" class="font-semibold text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white">{{ __('app.profile_export_json') }}</a>
                    <a href="{{ route('profile.exports.zip', $profile) }}" class="font-semibold text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white">{{ __('promises.export_zip') }}</a>
                </div>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('app.profile_save_settings') }}</flux:button>
            </div>
        </form>
    </section>

    <section class="app-card space-y-4 rounded-2xl p-5 sm:p-7">
        <flux:heading size="lg">{{ __('app.plan_title') }}</flux:heading>
        <div class="grid gap-2 text-sm sm:grid-cols-2">
            <div>{{ __('app.plan_current') }}: <span class="font-medium">{{ __('app.plan_tiers.'.$entitlement['tier']->value) }}</span></div>
            <div>{{ __('app.plan_status') }}: <span class="font-medium">{{ __('app.plan_statuses.'.$entitlement['status']->value) }}</span></div>
            @if ($entitlement['current_period_ends_at'] !== null)
                <div>{{ __('app.plan_period_end', ['date' => $entitlement['current_period_ends_at']]) }}</div>
            @endif
        </div>
        <div class="flex flex-wrap gap-2">
            @foreach ($planTiers as $tier)
                <span class="rounded-full border border-zinc-200 px-3 py-1 text-xs font-medium {{ $tier === $entitlement['tier'] ? 'bg-emerald-50 text-emerald-800' : 'text-zinc-600' }}">{{ __('app.plan_tiers.'.$tier->value) }}</span>
            @endforeach
        </div>
        <flux:text class="text-sm">{{ __('app.plan_no_lockout') }}</flux:text>
        <flux:text class="text-sm text-zinc-500">{{ $billingConfigured ? __('app.plan_billing_connected') : __('app.plan_billing_unavailable') }}</flux:text>
    </section>

    <section class="app-card space-y-4 rounded-2xl p-5 sm:p-7">
        <flux:heading size="lg">{{ __('app.metrics_title') }}</flux:heading>
        <flux:text class="text-sm text-zinc-500">{{ __('app.metrics_note') }}</flux:text>
        <div class="grid gap-3 text-sm sm:grid-cols-2">
            <div>{{ __('app.metric_records') }}: <span class="font-medium">{{ $metrics['records'] }}</span></div>
            <div>{{ __('app.metric_obligations_open') }}: <span class="font-medium">{{ $metrics['obligations_open'] }}</span></div>
            <div>{{ __('app.metric_payments_awaiting_confirmation') }}: <span class="font-medium">{{ $metrics['payments_awaiting_confirmation'] }}</span></div>
            <div>{{ __('app.metric_stale_open_balances') }}: <span class="font-medium">{{ $metrics['stale_open_balances'] }}</span></div>
            <div>{{ __('app.metric_pending_captures') }}: <span class="font-medium">{{ $metrics['pending_captures'] }}</span></div>
            <div>{{ __('app.metric_trusted_contacts_verified') }}: <span class="font-medium">{{ $metrics['trusted_contacts_verified'] }}</span></div>
            <div>{{ __('app.metric_trusted_contact_reviews_overdue') }}: <span class="font-medium">{{ $metrics['trusted_contact_reviews_overdue'] }}</span></div>
        </div>
    </section>
</div>

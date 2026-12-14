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
</div>

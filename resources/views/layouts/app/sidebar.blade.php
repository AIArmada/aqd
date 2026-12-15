<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ in_array(app()->getLocale(), ['ar', 'he', 'fa', 'ur'], true) ? 'rtl' : 'ltr' }}">
    <head>
        @include('partials.head')
    </head>
    <body class="app-body min-h-screen antialiased">
        <a href="#main-content" class="app-skip-link">{{ __('app.skip_to_content') }}</a>
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200/80 bg-white/80 shadow-[4px_0_24px_rgba(42,67,56,0.035)] backdrop-blur-xl dark:border-zinc-800/80 dark:bg-zinc-950/80 dark:shadow-[4px_0_24px_rgba(0,0,0,0.18)]">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('home') }}" wire:navigate />
                <div class="ms-auto flex items-center gap-1">
                    <flux:sidebar.collapse class="lg:hidden" />
                </div>
            </flux:sidebar.header>

            @php($currentProfile = request()->route('profile'))
            @php($accessibleProfiles = app(\App\Features\PromiseTracker\Services\ProfileAccess::class)->accessibleProfiles(auth()->user())->get())
            @php($navigationProfile = $currentProfile instanceof \App\Features\PromiseTracker\Models\FinancialProfile ? $currentProfile : $accessibleProfiles->first())
            <div class="px-3 py-3">
                <flux:dropdown align="start">
                    <flux:button variant="subtle" class="w-full justify-between" data-test="profile-switcher">
                        <span class="truncate">{{ $currentProfile instanceof \App\Features\PromiseTracker\Models\FinancialProfile ? $currentProfile->name : __('app.your_profiles') }}</span>
                        <flux:icon name="chevron-down" class="size-4" />
                    </flux:button>
                    <flux:menu>
                        @foreach ($accessibleProfiles as $accessibleProfile)
                            <flux:menu.item :href="route('today.index', ['profile' => $accessibleProfile])" wire:navigate>{{ $accessibleProfile->name }}</flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
            </div>

            @php($primaryNavigation = [
                    ['route' => 'today.index', 'icon' => 'home', 'label' => __('today.title'), 'active' => request()->routeIs('today.*')],
                    ['route' => 'promises.index', 'icon' => 'list-bullet', 'label' => __('promises.title'), 'active' => request()->routeIs('promises.index', 'promises.show')],
                    ... ($navigationProfile && auth()->user()->can('createObligation', $navigationProfile) ? [['route' => 'promises.create', 'icon' => 'plus', 'label' => __('today.add'), 'active' => request()->routeIs('promises.create')]] : []),
                    ['route' => 'people.index', 'icon' => 'user-group', 'label' => __('app.people'), 'active' => request()->routeIs('people.*')],
                    ['route' => 'plans.index', 'icon' => 'chart-bar', 'label' => __('app.plans'), 'active' => request()->routeIs('plans.*')],
                ])
            <flux:sidebar.nav>
                <flux:sidebar.group :heading="__('app.platform')" class="grid">
                    @if ($navigationProfile)
                        @foreach ($primaryNavigation as $nav)
                            <flux:sidebar.item :icon="$nav['icon']" :href="route($nav['route'], $navigationProfile)" :current="$nav['active']" wire:navigate>
                                {{ $nav['label'] }}
                            </flux:sidebar.item>
                        @endforeach
                    @else
                        <flux:sidebar.item icon="home" :href="route('home')" wire:navigate>{{ __('today.title') }}</flux:sidebar.item>
                    @endif
                </flux:sidebar.group>
                <flux:sidebar.group :heading="__('app.settings')" class="grid">
                    <flux:sidebar.item icon="arrow-up-tray" :href="$navigationProfile ? route('imports.index', $navigationProfile) : route('home')" :current="request()->routeIs('imports.*')" wire:navigate>
                        {{ __('app.imports') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="arrow-path-rounded-square" :href="$navigationProfile ? route('exchange-rates.index', ['profile' => $navigationProfile]) : route('home')" :current="request()->routeIs('exchange-rates.*')" wire:navigate>
                        {{ __('app.currency') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="cog" :href="$currentProfile instanceof \App\Features\PromiseTracker\Models\FinancialProfile && auth()->user()->can('update', $currentProfile) ? route('profile-settings.edit', ['profile' => $currentProfile]) : route('profile.edit')" :current="request()->routeIs('profile.edit', 'profile-settings.*', 'profile-tokens.*')" wire:navigate>
                        {{ __('app.settings') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="lifebuoy" :href="route('help.promise-support')" :current="request()->routeIs('help.*')" wire:navigate>
                        {{ __('app.help') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>
            </flux:sidebar.nav>

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <flux:header class="hidden border-b border-zinc-200/80 bg-white/70 backdrop-blur-xl dark:border-zinc-800/80 dark:bg-zinc-950/70 lg:flex">
            <flux:spacer />
            <x-notification-bell :unread-count="$unreadNotificationCount ?? 0" />
        </flux:header>

        <flux:header class="border-b border-zinc-200/80 bg-white/70 backdrop-blur-xl dark:border-zinc-800/80 dark:bg-zinc-950/70 lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            <x-notification-bell :unread-count="$unreadNotificationCount ?? 0" />

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('app.settings') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('app.log_out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @if ($navigationProfile)
            <nav data-test="mobile-primary-navigation" aria-label="{{ __('today.navigation') }}" class="fixed inset-x-0 bottom-0 z-30 flex items-stretch justify-around border-t border-zinc-200 bg-white px-1 pb-[env(safe-area-inset-bottom)] dark:border-zinc-700 dark:bg-zinc-950 lg:hidden">
                @foreach ($primaryNavigation as $nav)
                    <a href="{{ route($nav['route'], $navigationProfile) }}" wire:navigate @if ($nav['active']) aria-current="page" @endif class="flex min-h-14 min-w-0 flex-1 flex-col items-center justify-center gap-1 px-1 py-2 text-xs {{ $nav['active'] ? 'font-semibold text-emerald-700 dark:text-emerald-300' : 'text-zinc-600 dark:text-zinc-300' }}">
                        <flux:icon :name="$nav['icon']" class="size-5" />
                        <span class="text-center">{{ $nav['label'] }}</span>
                    </a>
                @endforeach
            </nav>
        @endif

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @include('partials.livewire-loading')

        @fluxScripts
    </body>
</html>

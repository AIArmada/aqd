<x-layouts::auth :title="__('legacy.status')">
    <main class="mx-auto flex w-full max-w-2xl flex-col gap-5 px-4 py-8">
        <section class="app-card rounded-2xl p-6 sm:p-8">
            <div class="app-eyebrow">{{ __('legacy.title') }}</div>
            <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-950 dark:text-white">{{ __('legacy.status') }}: {{ __('legacy.statuses.'.$status->value) }}</h1>

            @if (session('legacy-message'))
                <div class="mt-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('legacy-message') }}</div>
            @endif

            @if ($status->value === 'requested')
                <form method="POST" action="{{ route('legacy.verify', ['request' => $request->getKey()]) }}" class="mt-5 space-y-4">
                    @csrf
                    <label class="block text-sm font-medium">{{ __('legacy.code_label') }}
                        <input name="code" required inputmode="numeric" maxlength="6" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                    </label>
                    @error('code')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    <button type="submit" class="app-primary-link rounded-lg px-4 py-2.5 text-sm font-semibold">{{ __('legacy.verify') }}</button>
                </form>
            @endif

            @if ($status->value === 'approved' && $sessionMatches)
                <a href="{{ route('legacy.handover', ['request' => $request->getKey()]) }}" class="app-primary-link mt-5 inline-block rounded-lg px-4 py-2.5 text-sm font-semibold">{{ __('legacy.open_handover') }}</a>
            @endif

            <p class="mt-4 text-xs text-zinc-500">{{ __('legacy.legal_note') }}</p>
        </section>
    </main>
</x-layouts::auth>

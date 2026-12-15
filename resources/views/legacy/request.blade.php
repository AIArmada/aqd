<x-layouts::auth :title="__('legacy.request_title')">
    <main class="mx-auto flex w-full max-w-2xl flex-col gap-5 px-4 py-8">
        <section class="app-card rounded-2xl p-6 sm:p-8">
            <div class="app-eyebrow">{{ __('legacy.title') }}</div>
            <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-950 dark:text-white">{{ __('legacy.request_title') }}</h1>
            <p class="mt-3 text-sm text-zinc-600 dark:text-zinc-300">{{ __('legacy.intro') }}</p>
            <form method="POST" action="{{ route('legacy.request.submit', ['contact' => $contact->getKey()]) }}" class="mt-5 space-y-4">
                @csrf
                <label class="block text-sm font-medium">{{ __('legacy.reason') }}
                    <textarea name="reason" required maxlength="2000" rows="3" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900">{{ old('reason') }}</textarea>
                </label>
                <label class="block text-sm font-medium">{{ __('legacy.proof_reference') }}
                    <input name="proofReference" required maxlength="255" value="{{ old('proofReference') }}" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                </label>
                <p class="text-sm text-zinc-500">{{ __('legacy.proof_help') }}</p>
                @error('reason')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                @error('proofReference')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                @error('trustedContact')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                <button type="submit" class="app-primary-link rounded-lg px-4 py-2.5 text-sm font-semibold">{{ __('legacy.submit') }}</button>
            </form>
            <p class="mt-4 text-xs text-zinc-500">{{ __('legacy.legal_note') }}</p>
        </section>
    </main>
</x-layouts::auth>

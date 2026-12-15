<x-layouts::auth :title="__('legacy.handover_title')">
    <main class="mx-auto flex w-full max-w-3xl flex-col gap-5 px-4 py-8">
        <section class="app-card rounded-2xl p-6 sm:p-8">
            <div class="app-eyebrow">{{ __('legacy.title') }}</div>
            <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-950 dark:text-white">{{ __('legacy.handover_title') }}</h1>
            <p class="mt-3 text-sm text-zinc-600 dark:text-zinc-300">{{ __('legacy.handover_intro') }}</p>
            <p class="mt-2 text-xs text-zinc-500">{{ __('legacy.legal_note') }}</p>
            @if ($truncated ?? false)
                <p class="mt-2 text-sm text-amber-700 dark:text-amber-300" role="status">{{ __('legacy.handover_truncated') }}</p>
            @endif
        </section>

        @forelse ($records as $record)
            <section class="app-card rounded-2xl p-6 sm:p-8">
                <h2 class="text-lg font-semibold">{{ $record['title'] }}@if ($record['is_archived']) ({{ __('promises.filters.archived') }}) @endif</h2>
                @foreach ($record['guarantors'] as $guarantor)
                    <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ __('share.guaranteed_by') }}: {{ $guarantor }}</p>
                @endforeach
                <div class="mt-4 space-y-3">
                    @foreach ($record['obligations'] as $obligation)
                        <div class="rounded-xl bg-zinc-50 px-4 py-3 text-sm dark:bg-zinc-900">
                            <div class="font-medium">{{ $obligation['title'] }} · {{ __('promises.statuses.'.$obligation['status']) }}@if ($obligation['due_on']) · {{ __('share.agreement_due', ['date' => $obligation['due_on']]) }} @endif</div>
                            @foreach ($obligation['balance'] as $currency => $amount)
                                <div class="mt-1">{{ __('promises.directions.'.$obligation['direction']) }} · {{ \App\Features\PromiseTracker\Domain\Money\Money::display(abs((int) $amount), (string) $currency) }}</div>
                            @endforeach
                            @if ($obligation['last_confirmed_on'])
                                <div class="mt-1 text-xs text-zinc-500">{{ __('share.last_confirmed_on', ['date' => $obligation['last_confirmed_on']]) }}</div>
                            @endif
                            @foreach ($obligation['movements'] as $movement)
                                <div class="mt-1 text-zinc-600 dark:text-zinc-300">{{ $movement['occurred_on'] }} · {{ __('share.money_entries.'.$movement['entry']) }} · {{ \App\Features\PromiseTracker\Domain\Money\Money::display($movement['amount_minor'], $movement['currency']) }}</div>
                            @endforeach
                        </div>
                    @endforeach
                </div>
            </section>
        @empty
            <section class="app-card rounded-2xl p-6 sm:p-8">
                <p class="text-sm text-zinc-500">{{ __('legacy.no_records') }}</p>
            </section>
        @endforelse

        <section class="app-card rounded-2xl p-6 sm:p-8">
            <h2 class="text-lg font-semibold">{{ __('legacy.shared_evidence') }}</h2>
            <div class="mt-3 space-y-2 text-sm">
                @forelse ($evidence as $file)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <span>{{ __('promises.attachment_categories.'.$file['category']->value) }} · {{ $file['created_at'] }}</span>
                        <a class="underline" href="{{ route('legacy.evidence.download', ['request' => $request->getKey(), 'attachment' => $file['id']]) }}">{{ __('legacy.download') }}</a>
                    </div>
                @empty
                    <p class="text-zinc-500">{{ __('share.no_shared_evidence') }}</p>
                @endforelse
            </div>
        </section>
    </main>
</x-layouts::auth>

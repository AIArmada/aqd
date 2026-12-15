<div class="mx-auto flex w-full max-w-4xl flex-1 flex-col gap-6">
    @include('livewire.promises.detail.header')

    @if ($obligations->count() > 1)
        <section class="app-card rounded-2xl p-4" aria-label="{{ __('promises.select_part') }}">
            <flux:heading>{{ __('promises.select_part') }}</flux:heading>
            <div class="mt-3 flex flex-wrap gap-2">
                @foreach ($obligations as $part)
                    <button type="button" wire:key="select-part-{{ $part->id }}" wire:click="selectObligation('{{ $part->id }}')" wire:loading.attr="disabled" aria-pressed="{{ $part->id === $selectedObligationId ? 'true' : 'false' }}" class="rounded-lg border px-3 py-2 text-sm {{ $part->id === $selectedObligationId ? 'border-emerald-600 bg-emerald-50 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200' : 'border-zinc-300 dark:border-zinc-700' }}">
                        {{ $loop->iteration }}. {{ __('promises.subjects.'.$part->subject_type->value) }} · {{ __('promises.directions.'.$part->direction->value) }}
                    </button>
                @endforeach
            </div>
        </section>
    @endif

    @include('livewire.promises.detail.summary')

    @include('livewire.promises.detail.message')

    @include('livewire.promises.detail.proposals')

    <details wire:key="detail-notes-and-visibility" wire:ignore.self class="app-card rounded-2xl p-3">
        <summary class="min-h-11 cursor-pointer rounded-lg px-2 py-3 font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">{{ __('promises.notes_visibility') }}</summary>
        <div class="mt-2 space-y-4">
            @include('livewire.promises.detail.notes-and-visibility')
        </div>
    </details>

    @can('createShare', $record)
        <details wire:key="detail-sharing" wire:ignore.self class="app-card rounded-2xl p-3">
            <summary class="min-h-11 cursor-pointer rounded-lg px-2 py-3 font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">{{ __('promises.share_this_promise') }}</summary>
            <div class="mt-2 space-y-4">
                @include('livewire.promises.detail.sharing')
            </div>
        </details>
    @endcan

    <details wire:key="detail-participants" wire:ignore.self class="app-card rounded-2xl p-3">
        <summary class="min-h-11 cursor-pointer rounded-lg px-2 py-3 font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">{{ __('promises.parties') }}</summary>
        <div class="mt-2 space-y-4">
            @include('livewire.promises.detail.participants')
        </div>
    </details>

    @include('livewire.promises.detail.evidence')

    @if ($chargeObligation)
        <details wire:key="detail-terms-and-instalments" wire:ignore.self class="app-card rounded-2xl p-3">
            <summary class="min-h-11 cursor-pointer rounded-lg px-2 py-3 font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">{{ __('promises.terms_schedule') }}</summary>
            <div class="mt-2 space-y-4">
                @include('livewire.promises.detail.terms-and-instalments')
            </div>
        </details>
    @endif

    <details wire:key="detail-obligations" wire:ignore.self open class="app-card rounded-2xl p-3">
        <summary class="min-h-11 cursor-pointer rounded-lg px-2 py-3 font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">{{ __('promises.resolve_parts') }}</summary>
        <div class="mt-2 space-y-4">
            @include('livewire.promises.detail.obligations')
        </div>
    </details>

    <details wire:key="detail-reminders" wire:ignore.self class="app-card rounded-2xl p-3">
        <summary class="min-h-11 cursor-pointer rounded-lg px-2 py-3 font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">{{ __('promises.follow_up') }}</summary>
        <div class="mt-2 space-y-4">
            @include('livewire.promises.detail.reminders')
        </div>
    </details>

    <details wire:key="detail-history" wire:ignore.self open class="app-card rounded-2xl p-3">
        <summary class="min-h-11 cursor-pointer rounded-lg px-2 py-3 font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">{{ __('promises.history') }}</summary>
        <div class="mt-2 space-y-4">
            @include('livewire.promises.detail.history')
        </div>
    </details>

    @can('delete', $record)
        <details wire:key="detail-deletion" wire:ignore.self class="app-card rounded-2xl p-3">
            <summary class="min-h-11 cursor-pointer rounded-lg px-2 py-3 font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">{{ __('promises.advanced_actions') }}</summary>
            <div class="mt-2 space-y-4">
                @include('livewire.promises.detail.deletion')
            </div>
        </details>
    @endcan
</div>

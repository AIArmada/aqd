<div>
    <a href="{{ route('promises.index', $profile) }}" wire:navigate class="text-sm text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">{{ __('promises.back_to_promises') }}</a>
    <div class="app-eyebrow mt-6">{{ __('promises.detail') }}</div>
    @if ($editingDetails)
        <form wire:submit="updateDetails" class="mt-4 space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:input wire:model="promiseTitle" :label="__('promises.promise_title')" required />
            <flux:input wire:model="promiseDueOn" type="date" :label="__('promises.due_date')" :description="__('promises.past_dates_allowed')" />
            <div class="flex gap-2">
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('promises.save_details') }}</flux:button>
                <flux:button type="button" wire:click="$set('editingDetails', false)" variant="ghost" wire:loading.attr="disabled">{{ __('promises.cancel') }}</flux:button>
            </div>
        </form>
    @else
        <flux:heading size="xl" class="mt-2 text-3xl tracking-tight">{{ $record->title }}</flux:heading>
        @if ($obligation->due_on)
            <flux:text class="mt-2 text-sm">{{ __('promises.due', ['date' => $obligation->due_on->format('d M Y')]) }}@if ($hijriDueDates[$obligation->getKey()] ?? null) · {{ $hijriDueDates[$obligation->getKey()] }} {{ __('promises.hijri_suffix') }}@endif</flux:text>
        @endif
    @endif
    <flux:text class="mt-2 leading-6">{{ __('promises.keep_context') }}</flux:text>
    <div class="mt-3 flex flex-wrap items-center gap-2">
        <x-status-badge :tone="$record->visibility === \App\Features\PromiseTracker\Domain\Enums\RecordVisibility::Private ? 'warning' : 'info'" :label="__('promises.visibility_labels.'.$record->visibility->value)" />
        @if ($obligation->status === \App\Features\PromiseTracker\Domain\Enums\ObligationStatus::Settled && $obligation->closure_reason)
            <span class="text-sm text-zinc-500">{{ __('promises.closure_reasons.'.$obligation->closure_reason->value) }}</span>
        @endif
    </div>
    @can('update', $record)
        <div class="mt-4">
            <flux:button wire:click="beginEditingDetails" variant="ghost" wire:loading.attr="disabled">{{ __('promises.edit_details') }}</flux:button>
            @if ($record->is_archived)
                <flux:button wire:click="restore" wire:confirm="{{ __('promises.restore_confirm') }}" variant="ghost" wire:loading.attr="disabled">{{ __('promises.restore_promise') }}</flux:button>
            @else
                <flux:button wire:click="archive" wire:confirm="{{ __('promises.archive_confirm') }}" variant="ghost" wire:loading.attr="disabled">{{ __('promises.archive_promise') }}</flux:button>
            @endif
        </div>
    @endcan
</div>

@can('createObligation', $profile)
    <flux:button wire:click="addAnotherLikeThis" variant="ghost" wire:loading.attr="disabled">{{ __('promises.add_another_like_this') }}</flux:button>
@endcan

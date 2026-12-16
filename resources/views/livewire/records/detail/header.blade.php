<div>
    <a href="{{ route('records.index', $profile) }}" wire:navigate class="text-sm text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">{{ __('records.back_to_records') }}</a>
    <div class="app-eyebrow mt-6">{{ __('records.detail') }}</div>
    @if ($editingDetails)
        <form wire:submit="updateDetails" class="mt-4 space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:input wire:model="recordTitle" :label="__('records.record_title')" required />
            <flux:input wire:model="recordDueOn" type="date" :label="__('records.due_date')" :description="__('records.past_dates_allowed')" />
            <div class="flex gap-2">
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('records.save_details') }}</flux:button>
                <flux:button type="button" wire:click="$set('editingDetails', false)" variant="ghost" wire:loading.attr="disabled">{{ __('records.cancel') }}</flux:button>
            </div>
        </form>
    @else
        <flux:heading size="xl" class="mt-2 text-3xl tracking-tight">{{ $record->title }}</flux:heading>
        @if ($obligation->due_on)
            <flux:text class="mt-2 text-sm">{{ __('records.due', ['date' => $obligation->due_on->format('d M Y')]) }}@if ($hijriDueDates[$obligation->getKey()] ?? null) · {{ $hijriDueDates[$obligation->getKey()] }} {{ __('records.hijri_suffix') }}@endif</flux:text>
        @endif
    @endif
    <flux:text class="mt-2 leading-6">{{ __('records.keep_context') }}</flux:text>
    <div class="mt-3 flex flex-wrap items-center gap-2">
        <x-status-badge :tone="$record->visibility === \App\Features\Aqd\Domain\Enums\RecordVisibility::Private ? 'warning' : 'info'" :label="__('records.visibility_labels.'.$record->visibility->value)" />
        @if ($obligation->status === \App\Features\Aqd\Domain\Enums\ObligationStatus::Settled && $obligation->closure_reason)
            <span class="text-sm text-zinc-500">{{ __('records.closure_reasons.'.$obligation->closure_reason->value) }}</span>
        @endif
    </div>
    @can('update', $record)
        <div class="mt-4">
            <flux:button wire:click="beginEditingDetails" variant="ghost" wire:loading.attr="disabled">{{ __('records.edit_details') }}</flux:button>
            @if ($record->is_archived)
                <flux:button wire:click="restore" wire:confirm="{{ __('records.restore_confirm') }}" variant="ghost" wire:loading.attr="disabled">{{ __('records.restore_record') }}</flux:button>
            @else
                <flux:button wire:click="archive" wire:confirm="{{ __('records.archive_confirm') }}" variant="ghost" wire:loading.attr="disabled">{{ __('records.archive_record') }}</flux:button>
            @endif
        </div>
    @endcan
</div>

@can('createObligation', $profile)
    <flux:button wire:click="addAnotherLikeThis" variant="ghost" wire:loading.attr="disabled">{{ __('records.add_another_like_this') }}</flux:button>
@endcan

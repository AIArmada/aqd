@can('update', $record)
    <section class="app-card rounded-2xl p-5 sm:p-7">
        <form wire:submit="saveNote" class="space-y-4">
            <flux:textarea wire:model="recordNote" :label="__('promises.note')" :placeholder="__('promises.optional_note_context')" rows="3" />
            <div class="flex justify-end">
                <flux:button type="submit" variant="ghost" wire:loading.attr="disabled">{{ __('promises.save_note') }}</flux:button>
            </div>
        </form>
    </section>
@elseif ($record->note)
    <flux:text class="leading-6">{{ $record->note }}</flux:text>
@endcan

@can('update', $record)
    <section class="app-card rounded-2xl p-5 sm:p-7">
        <label class="flex items-start gap-3 text-sm">
            <input type="checkbox" wire:click="toggleHandoverDisclosure" @checked($record->is_handover_shared) class="mt-1 rounded border-zinc-300 text-emerald-600" />
            <span><span class="font-medium">{{ __('legacy.handover_disclosure') }}</span><span class="block text-zinc-500">{{ __('legacy.handover_disclosure_help') }}</span></span>
        </label>
    </section>
@endcan

@can('changeVisibility', $record)
    <section class="app-card rounded-2xl p-5 sm:p-7">
        <form wire:submit="saveVisibility" class="flex flex-col gap-3 sm:flex-row sm:items-end">
            <flux:select wire:model="visibility" :label="__('promises.visibility')">
                @foreach (\App\Features\PromiseTracker\Domain\Enums\RecordVisibility::cases() as $recordVisibility)
                    <flux:select.option value="{{ $recordVisibility->value }}">{{ __('promises.visibility_labels.'.$recordVisibility->value) }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:button type="submit" variant="ghost" wire:confirm="{{ __('promises.visibility_confirm') }}" wire:loading.attr="disabled">{{ __('promises.save_visibility') }}</flux:button>
        </form>
    </section>
@endcan

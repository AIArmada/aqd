@can('delete', $record)
    @if ($canDeleteRecord)
        <section class="app-card rounded-2xl border border-red-200 p-5 sm:p-7 dark:border-red-900/70">
            <flux:heading size="lg">{{ __('promises.danger_zone') }}</flux:heading>
            <flux:text class="mt-1">{{ __('promises.delete_empty_only') }}</flux:text>
            <flux:error name="record" />
            <div class="mt-5 flex flex-wrap gap-3">
                @if ($canRestartRecord)
                    <flux:button wire:click="restart" wire:confirm="{{ __('promises.restart_confirm') }}" variant="ghost" wire:loading.attr="disabled">{{ __('promises.restart_promise') }}</flux:button>
                @endif
                <flux:button wire:click="delete" wire:confirm="{{ __('promises.delete_confirm') }}" variant="danger" wire:loading.attr="disabled">{{ __('promises.delete_promise') }}</flux:button>
            </div>
        </section>
    @else
        <section class="app-card rounded-2xl border border-zinc-200 p-5 sm:p-7 dark:border-zinc-700">
            <flux:heading size="lg">{{ __('promises.deletion_unavailable') }}</flux:heading>
            <flux:text class="mt-1">{{ __('promises.delete_requirements') }}</flux:text>
        </section>
    @endif
@endcan

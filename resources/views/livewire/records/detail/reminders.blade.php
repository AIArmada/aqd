<section class="app-card rounded-2xl p-5 sm:p-7">
    <div class="flex items-start justify-between gap-4">
        <div><flux:heading size="lg">{{ __('records.follow_up') }}</flux:heading><flux:text class="mt-1">{{ __('records.reminder_description') }}</flux:text></div>
        @if ($obligation->due_on)<flux:text class="text-sm">{{ __('records.final_due', ['date' => $obligation->due_on->format('d M Y')]) }}@if ($hijriDueDates[$obligation->getKey()] ?? null) · {{ $hijriDueDates[$obligation->getKey()] }} {{ __('records.hijri_suffix') }}@endif</flux:text>@endif
    </div>
    @can('update', $record)
        <form wire:submit="scheduleReminder" class="mt-5 flex flex-col gap-3 sm:flex-row sm:items-end"><flux:input wire:model="reminderDate" type="date" :label="__('records.remind_me_on')" required /><flux:select wire:model="reminderChannel" :label="__('records.channel')"><flux:select.option value="database">{{ __('records.in_app') }}</flux:select.option><flux:select.option value="mail">{{ __('records.email') }}</flux:select.option></flux:select><flux:button type="submit" variant="ghost" wire:loading.attr="disabled">{{ __('records.remind_me') }}</flux:button></form>
    @endcan
    @if ($obligation->reminders->isNotEmpty())
        <div class="mt-5 space-y-2">
            @foreach ($obligation->reminders as $reminder)
                <div wire:key="reminder-{{ $reminder->id }}" class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-zinc-50 px-3 py-2 text-sm dark:bg-zinc-900">
                    <span>{{ __('records.reminder_statuses.'.$reminder->status->value) }} · {{ $reminder->remind_on->format('d M Y') }}</span>
                    @can('update', $record)
                        @if ($reminder->status !== \App\Features\Aqd\Domain\Enums\ReminderStatus::Dismissed && $reminder->status !== \App\Features\Aqd\Domain\Enums\ReminderStatus::Sent)
                            <div class="flex gap-2">
                                <button type="button" wire:click="snoozeReminder('{{ $reminder->id }}')" wire:loading.attr="disabled" class="text-zinc-500 hover:underline">{{ __('app.snooze') }}</button>
                                <button type="button" wire:click="dismissReminder('{{ $reminder->id }}')" wire:confirm="{{ __('records.dismiss_reminder_confirm') }}" wire:loading.attr="disabled" class="text-red-700 hover:underline">{{ __('records.dismiss') }}</button>
                            </div>
                        @endif
                    @endcan
                </div>
            @endforeach
        </div>
    @endif
</section>

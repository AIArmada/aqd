@can('update', $record)
    @if ($chargeObligation)
        <section id="promise-message" class="app-card rounded-2xl p-5 sm:p-7">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <flux:heading size="lg">{{ __('promises.message') }}</flux:heading>
                    <flux:text class="mt-1">{{ __('promises.not_sent_automatically') }}</flux:text>
                </div>
                @if (in_array('hardship_request', $messageTemplates, true))
                    <flux:button type="button" wire:click="requestPauseMessage" variant="ghost">{{ __('promises.request_pause') }}</flux:button>
                @endif
            </div>
            @if ($messageTemplates === [])
                <flux:text class="mt-4">{{ __('templates.unavailable') }}</flux:text>
            @else
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <flux:select wire:model.live="messageTemplate" :label="__('promises.template')">
                    @foreach ($messageTemplates as $templateKey)
                        <flux:select.option value="{{ $templateKey }}">{{ __('templates.labels.'.$templateKey, [], $messageLocale) }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="messageLocale" :label="__('promises.language')">
                    <flux:select.option value="en">{{ __('promises.english') }}</flux:select.option>
                    <flux:select.option value="ms">{{ __('promises.bahasa_melayu') }}</flux:select.option>
                </flux:select>
            </div>
            <div class="mt-3" x-data="{ copied: false }">
                <label class="mt-3 block text-sm font-medium text-zinc-700 dark:text-zinc-200">{{ __('promises.preview') }}<textarea x-ref="message" readonly rows="5" class="mt-1 block w-full rounded-xl border border-zinc-300 bg-zinc-50 px-3 py-2 text-sm text-zinc-800 shadow-sm dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100">{{ $messagePreview }}</textarea></label>
                <div class="mt-3 flex flex-wrap gap-2">
                    <flux:button type="button" variant="primary" x-on:click="navigator.clipboard.writeText($refs.message.value).then(() => copied = true)">{{ __('promises.copy_message') }}</flux:button>
                    <span x-show="copied" x-cloak class="self-center text-sm text-emerald-700">{{ __('promises.copied') }}</span>
                    @if ($whatsAppUrl)
                        <a href="{{ $whatsAppUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center rounded-lg border border-zinc-300 px-4 py-2 text-sm font-semibold text-zinc-700 hover:bg-zinc-50">{{ __('promises.open_whatsapp') }}</a>
                    @endif
                </div>
            </div>
            @endif
        </section>
    @endif
@endcan

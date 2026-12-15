<div class="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6">
    <div>
        <a href="{{ route('promises.index', $profile) }}" wire:navigate class="text-sm text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">{{ __('promises.back_to_promises') }}</a>
        <div class="app-eyebrow mt-6">{{ $profile->name }}</div>
        <flux:heading size="xl" class="mt-2 text-3xl tracking-tight">{{ __('app.import_title') }}</flux:heading>
        <flux:text class="mt-2 leading-6">{{ __('app.import_private_intro') }}</flux:text>
    </div>

    @can('createObligation', $profile)
        <section class="app-card rounded-2xl p-5 sm:p-7">
            <form wire:submit="upload" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                <div class="flex-1"><label for="statement-file" class="block text-sm font-medium">{{ __('app.import_csv') }}</label><input id="statement-file" wire:model="file" type="file" accept=".csv,.txt" class="mt-2 block w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm" /></div>
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('app.import_build') }}</flux:button>
            </form>
            <flux:text class="mt-3 text-sm">{{ __('promises.csv_help') }}</flux:text>
            @error('file')<flux:text role="alert" class="mt-2 text-red-700">{{ $message }}</flux:text>@enderror
            <form wire:submit="extractUpload" class="mt-4 flex flex-col gap-3 border-t border-zinc-200/80 pt-4 sm:flex-row sm:items-end dark:border-zinc-700">
                <div class="flex-1"><label for="extract-file" class="block text-sm font-medium">{{ __('app.extract_file') }}</label><input id="extract-file" wire:model="extractFile" type="file" accept=".txt,.pdf,.png,.jpg,.jpeg,.webp,.webm,.mp3,.wav" class="mt-2 block w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm" /></div>
                <flux:select wire:model="extractSource" :label="__('app.extract_source')">
                    <flux:select.option value="statement">{{ __('app.capture_sources.statement') }}</flux:select.option>
                    <flux:select.option value="pdf">{{ __('app.capture_sources.pdf') }}</flux:select.option>
                    <flux:select.option value="image">{{ __('app.capture_sources.image') }}</flux:select.option>
                    <flux:select.option value="voice">{{ __('app.capture_sources.voice') }}</flux:select.option>
                </flux:select>
                <flux:button type="submit" wire:loading.attr="disabled">{{ __('app.extract_build') }}</flux:button>
            </form>
            <flux:text class="mt-2 text-sm">{{ __('app.extract_help') }}</flux:text>
            @error('extractFile')<flux:text role="alert" class="mt-2 text-red-700">{{ $message }}</flux:text>@enderror
        </section>
    @endcan

    @can('createObligation', $profile)
        <section class="app-card rounded-2xl p-5 sm:p-7">
            <flux:heading size="lg">{{ __('app.offline_capture_title') }}</flux:heading>
            <flux:text class="mt-1 text-sm">{{ __('app.offline_capture_intro') }}</flux:text>
            <form id="offline-capture-form" data-url="{{ route('imports.capture.offline.store', $profile) }}" data-account="{{ substr(hash('sha256', (string) auth()->id()), 0, 32) }}" data-saved-message="{{ __('app.capture_add') }}" data-queued-message="{{ __('app.offline_queue_saved') }}" data-passphrase-message="{{ __('app.offline_passphrase_required') }}" data-queue-full-message="{{ __('app.offline_queue_full') }}" data-unavailable-message="{{ __('app.offline_unavailable') }}" data-rejected-message="{{ __('app.offline_rejected') }}" data-too-large-message="{{ __('app.offline_too_large') }}" data-count-message="{{ __('app.offline_queue_count') }}" data-dropped-message="{{ __('app.offline_dropped') }}" data-decode-failed-message="{{ __('app.offline_decode_failed') }}" data-failed-prefix="{{ __('app.offline_item_failed') }}" data-discard-message="{{ __('app.offline_discard') }}" data-cleared-message="{{ __('app.offline_cleared') }}" class="mt-4 grid gap-3 sm:grid-cols-3">
                @csrf
                <label class="block text-sm font-medium">{{ __('app.capture_party') }}<input name="partyName" class="mt-1 block w-full rounded-lg border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900" /></label>
                <label class="block text-sm font-medium">{{ __('app.capture_amount') }}<input name="amount" inputmode="decimal" class="mt-1 block w-full rounded-lg border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900" /></label>
                <label class="block text-sm font-medium">{{ __('app.capture_currency') }}<input name="currency" maxlength="3" value="{{ $profile->base_currency }}" class="mt-1 block w-full rounded-lg border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900" /></label>
                <label class="block text-sm font-medium">{{ __('app.capture_date') }}<input type="date" name="occurredOn" class="mt-1 block w-full rounded-lg border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900" /></label>
                <label class="block text-sm font-medium">{{ __('app.capture_direction') }}
                    <select name="direction" class="mt-1 block w-full rounded-lg border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                        <option value="">{{ __('app.capture_unknown') }}</option>
                        <option value="payable">{{ __('promises.directions.payable') }}</option>
                        <option value="receivable">{{ __('promises.directions.receivable') }}</option>
                    </select>
                </label>
                <label class="block text-sm font-medium">{{ __('app.capture_reference') }}<input name="externalReference" class="mt-1 block w-full rounded-lg border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900" /></label>
                <label class="block text-sm font-medium sm:col-span-3">{{ __('app.capture_subject') }}<input name="description" class="mt-1 block w-full rounded-lg border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900" /></label>
                <input type="hidden" name="source" value="manual" />
                <label class="block text-sm font-medium sm:col-span-2">{{ __('app.offline_passphrase_label') }}
                    <input id="offline-passphrase" type="password" autocomplete="off" class="mt-1 block w-full rounded-lg border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                    <span class="mt-1 block text-xs font-normal text-zinc-500">{{ __('app.offline_passphrase_hint') }}</span>
                </label>
                <div class="flex items-center gap-3">
                    <flux:button type="submit">{{ __('app.capture_add') }}</flux:button>
                </div>
            </form>
            <div class="mt-4 border-t border-zinc-200/80 pt-4 dark:border-zinc-700">
                <div class="flex flex-wrap items-center gap-3">
                    <span id="offline-queue-count" class="text-sm text-zinc-600 dark:text-zinc-300"></span>
                    <button type="button" id="offline-review-btn" class="text-sm font-semibold text-emerald-700 hover:underline">{{ __('app.offline_review_button') }}</button>
                    <button type="button" id="offline-sync-btn" class="text-sm font-semibold text-emerald-700 hover:underline" disabled>{{ __('app.capture_sync_now') }}</button>
                    <button type="button" id="offline-clear-btn" class="text-sm font-semibold text-red-700 hover:underline">{{ __('app.offline_clear_button') }}</button>
                </div>
                <div id="offline-queue-list" class="mt-3 space-y-2"></div>
            </div>
            <p id="offline-capture-status" role="status" aria-live="polite" class="mt-2 text-sm text-emerald-700 dark:text-emerald-300"></p>
        </section>

        <section class="app-card rounded-2xl p-5 sm:p-7">
            <flux:heading size="lg">{{ __('app.capture_title') }}</flux:heading>
            <flux:text class="mt-1 text-sm">{{ __('app.capture_intro') }}</flux:text>
            <form wire:submit="capture" class="mt-4 grid gap-3 sm:grid-cols-3">
                <flux:input wire:model="captureParty" :label="__('app.capture_party')" />
                <flux:input wire:model="captureAmount" :label="__('app.capture_amount')" inputmode="decimal" />
                <flux:input wire:model="captureCurrency" :label="__('app.capture_currency')" maxlength="3" />
                <flux:input type="date" wire:model="captureDate" :label="__('app.capture_date')" />
                <flux:select wire:model="captureDirection" :label="__('app.capture_direction')">
                    <flux:select.option value="">{{ __('app.capture_unknown') }}</flux:select.option>
                    <flux:select.option value="payable">{{ __('promises.directions.payable') }}</flux:select.option>
                    <flux:select.option value="receivable">{{ __('promises.directions.receivable') }}</flux:select.option>
                </flux:select>
                <flux:input wire:model="captureReference" :label="__('app.capture_reference')" />
                <div class="sm:col-span-3"><flux:input wire:model="captureDescription" :label="__('app.capture_subject')" /></div>
                <div><flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('app.capture_add') }}</flux:button></div>
            </form>
            @error('amount')<flux:text role="alert" class="mt-2 text-red-700">{{ $message }}</flux:text>@enderror
            @error('capture')<flux:text role="alert" class="mt-2 text-red-700">{{ $message }}</flux:text>@enderror
        </section>
    @endcan

    @can('createObligation', $profile)
        <section class="app-card rounded-2xl p-5 sm:p-7">
            <flux:heading size="lg">{{ __('app.reconciliation_title') }}</flux:heading>
            <flux:text class="mt-1 text-sm">{{ __('app.reconciliation_intro') }}</flux:text>

            <div class="mt-4 space-y-2">
                @forelse ($reconciliation['awaiting_confirmation'] as $awaiting)
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-zinc-50 px-4 py-3 text-sm dark:bg-zinc-900" wire:key="awaiting-{{ $awaiting['id'] }}">
                        <span>
                            {{ $awaiting['obligation_title'] }} · {{ \App\Features\PromiseTracker\Domain\Money\Money::display($awaiting['amount_minor'], $awaiting['currency']) }} · {{ $awaiting['occurred_on'] }}
                            @if ($awaiting['source_reference']) · {{ $awaiting['source_reference'] }} @endif
                            @if ($awaiting['reported_by_name']) · {{ $awaiting['reported_by_name'] }} @endif
                        </span>
                        <span class="flex gap-3">
                            <button type="button" wire:click="confirmMovement('{{ $awaiting['id'] }}')" wire:confirm="{{ __('app.reconciliation_title') }}?" wire:loading.attr="disabled" class="font-semibold text-emerald-700 hover:underline">{{ __('app.confirm_movement') }}</button>
                            <button type="button" wire:click="dismissMovement('{{ $awaiting['id'] }}')" wire:confirm="{{ __('app.reconciliation_title') }}?" wire:loading.attr="disabled" class="text-red-700 hover:underline">{{ __('app.dismiss_movement') }}</button>
                        </span>
                    </div>
                @empty
                    <p class="text-sm text-zinc-500">{{ __('app.nothing_to_reconcile') }}</p>
                @endforelse
            </div>

            @if ($reconciliation['duplicate_references'] !== [])
                <div class="mt-4 text-sm">
                    <div class="font-medium">{{ __('app.duplicate_references') }}</div>
                    @foreach ($reconciliation['duplicate_references'] as $duplicate)
                        <div class="mt-1 text-amber-800 dark:text-amber-200">{{ $duplicate['source_reference'] }} · {{ \App\Features\PromiseTracker\Domain\Money\Money::display($duplicate['amount_minor'], $duplicate['currency']) }} · {{ $duplicate['occurred_on'] }} · ×{{ $duplicate['count'] }}</div>
                    @endforeach
                </div>
            @endif

            @if ($reconciliation['unmatched_imports'] !== [])
                <div class="mt-4 text-sm">
                    <div class="font-medium">{{ __('app.unmatched_imports') }} ({{ count($reconciliation['unmatched_imports']) }})</div>
                </div>
            @endif

            <p class="mt-3 text-xs text-zinc-500">{{ __('app.confirmed_without_reference') }}: {{ $reconciliation['confirmed_without_reference_90d'] }}</p>
        </section>
    @endcan

    @forelse ($batches as $batch)
        <section class="app-card overflow-hidden rounded-2xl">
            <div class="border-b border-zinc-200/80 px-5 py-5 dark:border-zinc-700/80"><flux:heading size="lg">{{ $batch->filename }}</flux:heading><flux:text class="mt-1 text-sm">{{ __('app.import_rows', ['count' => $batch->row_count]) }}</flux:text></div>
            <div class="divide-y divide-zinc-200/80 dark:divide-zinc-700/80">
                @foreach ($batch->rows as $row)
                    <div wire:key="import-row-{{ $row->id }}" class="flex flex-col gap-3 px-5 py-4">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <div class="font-medium">{{ $row->amount_minor !== null && $row->currency !== null ? \App\Features\PromiseTracker\Domain\Money\Money::display($row->amount_minor, $row->currency) : __('app.capture_unknown') }}@if ($row->party_name) · {{ $row->party_name }} @endif</div>
                                <div class="mt-1 text-sm text-zinc-500">{{ $row->occurred_on?->format('d M Y') ?? __('app.capture_unknown') }} · {{ $row->description ?? __('app.import_no_description') }} · {{ __('app.capture_sources.'.$row->source) }}@if ($row->external_reference) · {{ $row->external_reference }} @endif</div>
                                <div class="mt-1 text-xs text-zinc-500">{{ $row->suggestedObligation?->title ? __('app.import_suggested', ['title' => $row->suggestedObligation->title]) : __('app.import_no_match') }}@if ($row->confidence_bps !== null) · {{ __('app.capture_confidence', ['percent' => intdiv($row->confidence_bps, 100)]) }} @endif</div>
                                @if (($row->unknown_fields ?? []) !== [])
                                    <div class="mt-1 flex flex-wrap gap-1">@foreach ($row->unknown_fields as $unknown)<span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-900 dark:bg-amber-950 dark:text-amber-200">{{ __('app.capture_unknowns.'.$unknown) }}</span>@endforeach</div>
                                @endif
                            </div>
                            <div class="flex items-center gap-3 text-sm"><span class="text-zinc-500">{{ match ($row->status->value) { 'pending' => __('app.import_pending'), 'matched' => __('app.import_matched'), 'dismissed' => __('app.import_dismissed') } }}</span>@can('createObligation', $profile) @if ($row->status === \App\Features\PromiseTracker\Domain\Enums\ImportRowStatus::Pending) @if ($row->suggestedObligation)<button type="button" wire:click="confirm('{{ $row->id }}')" wire:confirm="{{ __('app.import_confirm_question') }}" wire:loading.attr="disabled" class="font-semibold text-emerald-700 hover:underline">{{ __('app.import_confirm') }}</button>@endif <button type="button" wire:click="dismiss('{{ $row->id }}')" wire:confirm="{{ __('app.import_dismiss_question') }}" wire:loading.attr="disabled" class="text-red-700 hover:underline">{{ __('app.import_dismiss') }}</button>@endif @endcan</div>
                        </div>
                        @can('createObligation', $profile)
                            @if ($row->status === \App\Features\PromiseTracker\Domain\Enums\ImportRowStatus::Pending)
                                <form wire:submit="assignRow('{{ $row->id }}')" class="grid gap-2 sm:grid-cols-4">
                                    <flux:select wire:model="assignObligationId.{{ $row->id }}" :label="__('app.capture_assign')">
                                        <flux:select.option value="">{{ __('app.capture_unknown') }}</flux:select.option>
                                        @foreach ($assignableObligations as $assignable)
                                            <flux:select.option value="{{ $assignable->id }}">{{ $assignable->title }} · {{ $assignable->moneySubject?->currency }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    <flux:input wire:model="assignParty.{{ $row->id }}" :label="__('app.capture_party')" />
                                    <flux:input wire:model="assignAmount.{{ $row->id }}" :label="__('app.capture_amount')" inputmode="decimal" />
                                    <flux:input type="date" wire:model="assignDate.{{ $row->id }}" :label="__('app.capture_date')" />
                                    <flux:input wire:model="assignCurrency.{{ $row->id }}" :label="__('app.capture_currency')" maxlength="3" />
                                    <flux:select wire:model="assignDirection.{{ $row->id }}" :label="__('app.capture_direction')">
                                        <flux:select.option value="">{{ __('app.capture_unknown') }}</flux:select.option>
                                        <flux:select.option value="payable">{{ __('promises.directions.payable') }}</flux:select.option>
                                        <flux:select.option value="receivable">{{ __('promises.directions.receivable') }}</flux:select.option>
                                    </flux:select>
                                    <div class="flex items-end"><flux:button type="submit">{{ __('app.capture_assign') }}</flux:button></div>
                                </form>
                                @if ($row->amount_minor !== null)
                                    <form wire:submit="allocateRow('{{ $row->id }}')" class="grid gap-2">
                                        <div class="text-sm font-medium">{{ __('app.split_title') }}</div>
                                        @foreach ($splitRows[$row->id] ?? [['obligationId' => '', 'amount' => ''], ['obligationId' => '', 'amount' => '']] as $index => $split)
                                            <div class="grid gap-2 sm:grid-cols-2" wire:key="split-{{ $row->id }}-{{ $index }}">
                                                <flux:select wire:model="splitRows.{{ $row->id }}.{{ $index }}.obligationId" :label="__('app.capture_assign')">
                                                    <flux:select.option value="">{{ __('app.capture_unknown') }}</flux:select.option>
                                                    @foreach ($assignableObligations as $assignable)
                                                        <flux:select.option value="{{ $assignable->id }}">{{ $assignable->title }} · {{ $assignable->moneySubject?->currency }}</flux:select.option>
                                                    @endforeach
                                                </flux:select>
                                                <flux:input wire:model="splitRows.{{ $row->id }}.{{ $index }}.amount" :label="__('app.capture_amount')" inputmode="decimal" />
                                            </div>
                                        @endforeach
                                        <div class="flex gap-2">
                                            <flux:button type="button" wire:click="addSplitRow('{{ $row->id }}')">{{ __('app.split_add') }}</flux:button>
                                            <flux:button type="submit" variant="primary">{{ __('app.split_allocate') }}</flux:button>
                                        </div>
                                    </form>
                                @endif
                            @endif
                        @endcan
                        @error('row')<flux:text role="alert" class="text-red-700">{{ $message }}</flux:text>@enderror
                        @error('allocations')<flux:text role="alert" class="text-red-700">{{ $message }}</flux:text>@enderror
                        @error('obligationId')<flux:text role="alert" class="text-red-700">{{ $message }}</flux:text>@enderror
                    </div>
                @endforeach
            </div>
        </section>
    @empty
        <div class="app-card px-5 py-10 text-center text-sm text-zinc-500">{{ __('app.import_empty') }}</div>
    @endforelse

    @can('createObligation', $profile)
        <section class="app-card space-y-4 rounded-2xl p-5 sm:p-7">
            <div>
                <flux:heading size="lg">{{ __('promises.restore_title') }}</flux:heading>
                <flux:text class="mt-1">{{ __('promises.restore_help') }}</flux:text>
            </div>
            <form wire:submit="restore" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                <div class="flex-1"><label for="restore-file" class="block text-sm font-medium">{{ __('promises.restore_file') }}</label><input id="restore-file" wire:model="restoreFile" type="file" accept=".zip" class="mt-2 block w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm" /></div>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('promises.restore_upload') }}</flux:button>
            </form>
            @error('restoreFile')<flux:text role="alert" class="text-sm text-red-700">{{ $message }}</flux:text>@enderror
        </section>
    @endcan
</div>

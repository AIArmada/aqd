<div class="mx-auto flex w-full max-w-2xl flex-1 flex-col gap-6">
    <div>
        <a href="{{ route('records.index', $profile) }}" wire:navigate class="text-sm text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">{{ __('records.back_to_records') }}</a>
        <div class="app-eyebrow mt-6">{{ $profile->name }}</div>
        <flux:heading size="xl" class="mt-2 text-3xl tracking-tight">{{ __('records.create_title') }}</flux:heading>
        <flux:text class="mt-2 leading-6">{{ __('records.create_intro') }}</flux:text>
    </div>

    <form wire:submit="save" x-data="dirtyForm({ partyName: $wire.entangle('partyName'), partyId: $wire.entangle('partyId'), purpose: $wire.entangle('purpose'), currency: $wire.entangle('currency'), subjectType: $wire.entangle('subjectType'), direction: $wire.entangle('direction'), amount: $wire.entangle('amount'), dueOn: $wire.entangle('dueOn'), note: $wire.entangle('note'), visibility: $wire.entangle('visibility'), quantityName: $wire.entangle('quantityName'), quantityTotal: $wire.entangle('quantityTotal'), quantityUnit: $wire.entangle('quantityUnit'), doneCriteria: $wire.entangle('doneCriteria'), isFractionable: $wire.entangle('isFractionable') }, @js(__('records.unsaved_changes_confirm')), @js(route('records.index', $profile, absolute: false)))" x-bind:data-dirty="isDirty() ? 'true' : 'false'" x-on:record-draft-saved.window="$nextTick(() => { original = snapshot(); })" class="app-card space-y-6 rounded-2xl p-5 sm:p-7">
        <p class="text-sm text-zinc-600 dark:text-zinc-400">{{ __('records.draft_description') }}</p>
        @if ($hasDraft)
            <div class="flex flex-wrap items-center gap-2 rounded-xl border border-zinc-200 p-3 dark:border-zinc-700" role="status">
                <span class="text-sm">{{ __('records.draft_available') }}</span>
                <flux:button type="button" wire:click="resumeDraft" wire:confirm="{{ __('records.resume_draft_confirm') }}" wire:loading.attr="disabled" variant="ghost">{{ __('records.resume_draft') }}</flux:button>
                <flux:button type="button" wire:click="discardDraft" wire:confirm="{{ __('records.discard_draft_confirm') }}" wire:loading.attr="disabled" variant="ghost">{{ __('records.discard_draft') }}</flux:button>
            </div>
        @endif
        @if ($errors->any())
            <ul role="alert" class="list-disc space-y-1 pl-5 text-sm text-red-700 dark:text-red-300">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        <div class="relative">
            <flux:input wire:model.live.debounce.250ms="partyName" :label="__('records.who')" :placeholder="__('records.person_placeholder')" :description="__('records.choose_or_new_person')" required autofocus />
            @if ($partyMatches->isNotEmpty())
                <div class="absolute inset-x-0 top-full z-10 mt-1 overflow-hidden rounded-xl border border-zinc-200 bg-white p-1 shadow-lg dark:border-zinc-700 dark:bg-zinc-900">
                    @foreach ($partyMatches as $partyMatch)
                        <button type="button" wire:click="selectParty('{{ $partyMatch->id }}')" wire:key="party-{{ $partyMatch->id }}" wire:loading.attr="disabled" class="flex min-h-11 w-full items-center justify-between rounded-lg px-3 py-2 text-start text-sm hover:bg-zinc-100 dark:hover:bg-zinc-800">
                            <span class="font-medium text-zinc-900 dark:text-white">{{ $partyMatch->displayName() }}</span>
                            <span class="text-xs text-zinc-500">{{ __('records.use_existing') }}</span>
                        </button>
                    @endforeach
                </div>
            @endif
            @if ($partyId)
                <p class="mt-2 text-xs font-medium text-emerald-700 dark:text-emerald-300">{{ __('records.using_existing_person') }}</p>
            @endif
        </div>

        <flux:select wire:model.live="template" :label="__('records.template_label')">
            <flux:select.option value="">{{ __('records.template_none') }}</flux:select.option>
            @foreach (\App\Features\Aqd\Domain\Obligations\ObligationTemplates::all() as $templateKey => $templateDefinition)
                <flux:select.option value="{{ $templateKey }}">{{ __($templateDefinition['label']) }}</flux:select.option>
            @endforeach
        </flux:select>

        <fieldset>
            <legend class="mb-2 text-sm font-medium text-zinc-900 dark:text-white">{{ __('records.kind_of_record') }}</legend>
            <div class="grid gap-3 sm:grid-cols-3">
                <button type="button" wire:click="selectSubjectType('{{ \App\Features\Aqd\Domain\Enums\SubjectType::Money->value }}')" wire:loading.attr="disabled" aria-pressed="{{ $subjectType === \App\Features\Aqd\Domain\Enums\SubjectType::Money ? 'true' : 'false' }}" class="{{ $subjectType === \App\Features\Aqd\Domain\Enums\SubjectType::Money ? 'border-emerald-600 bg-emerald-50 text-emerald-950 ring-2 ring-emerald-600/20 dark:border-emerald-400 dark:bg-emerald-950/30 dark:text-emerald-100' : 'border-zinc-200 bg-white text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200' }} min-h-14 rounded-xl border px-4 py-3 text-start text-sm font-semibold transition">{{ __('records.subjects.money') }}</button>
                <button type="button" wire:click="selectSubjectType('{{ \App\Features\Aqd\Domain\Enums\SubjectType::Quantity->value }}')" wire:loading.attr="disabled" aria-pressed="{{ $subjectType === \App\Features\Aqd\Domain\Enums\SubjectType::Quantity ? 'true' : 'false' }}" class="{{ $subjectType === \App\Features\Aqd\Domain\Enums\SubjectType::Quantity ? 'border-cyan-600 bg-cyan-50 text-cyan-950 ring-2 ring-cyan-600/20 dark:border-cyan-400 dark:bg-cyan-950/30 dark:text-cyan-100' : 'border-zinc-200 bg-white text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200' }} min-h-14 rounded-xl border px-4 py-3 text-start text-sm font-semibold transition">{{ __('records.subjects.quantity') }}</button>
                <button type="button" wire:click="selectSubjectType('{{ \App\Features\Aqd\Domain\Enums\SubjectType::Commitment->value }}')" wire:loading.attr="disabled" aria-pressed="{{ $subjectType === \App\Features\Aqd\Domain\Enums\SubjectType::Commitment ? 'true' : 'false' }}" class="{{ $subjectType === \App\Features\Aqd\Domain\Enums\SubjectType::Commitment ? 'border-amber-600 bg-amber-50 text-amber-950 ring-2 ring-amber-600/20 dark:border-amber-400 dark:bg-amber-950/30 dark:text-amber-100' : 'border-zinc-200 bg-white text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200' }} min-h-14 rounded-xl border px-4 py-3 text-start text-sm font-semibold transition">{{ __('records.subjects.commitment') }}</button>
            </div>
        </fieldset>

        <fieldset>
            <legend class="mb-2 text-sm font-medium text-zinc-900 dark:text-white">{{ __('records.direction') }}</legend>
            <div class="grid gap-3 sm:grid-cols-2">
                <button type="button" wire:click="selectDirection('{{ \App\Features\Aqd\Domain\Enums\Direction::Payable->value }}')" wire:loading.attr="disabled" aria-pressed="{{ $direction === \App\Features\Aqd\Domain\Enums\Direction::Payable->value ? 'true' : 'false' }}" class="{{ $direction === \App\Features\Aqd\Domain\Enums\Direction::Payable->value ? 'border-emerald-600 bg-emerald-50 text-emerald-950 ring-2 ring-emerald-600/20 dark:border-emerald-400 dark:bg-emerald-950/30 dark:text-emerald-100' : 'border-zinc-200 bg-white text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200' }} min-h-16 rounded-xl border px-4 py-3 text-start text-sm font-semibold transition">
                    <span class="block">{{ __('records.directions.payable') }}</span>
                    <span class="mt-1 block text-xs font-normal opacity-70">{{ __('records.direction_descriptions.payable.'.$subjectType->value) }}</span>
                </button>
                <button type="button" wire:click="selectDirection('{{ \App\Features\Aqd\Domain\Enums\Direction::Receivable->value }}')" wire:loading.attr="disabled" aria-pressed="{{ $direction === \App\Features\Aqd\Domain\Enums\Direction::Receivable->value ? 'true' : 'false' }}" class="{{ $direction === \App\Features\Aqd\Domain\Enums\Direction::Receivable->value ? 'border-cyan-600 bg-cyan-50 text-cyan-950 ring-2 ring-cyan-600/20 dark:border-cyan-400 dark:bg-cyan-950/30 dark:text-cyan-100' : 'border-zinc-200 bg-white text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200' }} min-h-16 rounded-xl border px-4 py-3 text-start text-sm font-semibold transition">
                    <span class="block">{{ __('records.directions.receivable') }}</span>
                    <span class="mt-1 block text-xs font-normal opacity-70">{{ __('records.direction_descriptions.receivable.'.$subjectType->value) }}</span>
                </button>
            </div>
        </fieldset>

        @if ($subjectType === \App\Features\Aqd\Domain\Enums\SubjectType::Money)
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="amount" type="text" inputmode="decimal" :label="__('records.how_much')" placeholder="0.00" :description="__('records.amount_in', ['currency' => $currency])" required />
                <flux:select wire:model="currency" :label="__('records.currency')" required>
                    @foreach (\App\Features\Aqd\Domain\Money\Currency::codes() as $currencyCode)
                        <flux:select.option value="{{ $currencyCode }}">{{ $currencyCode }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <div class="space-y-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:select wire:model.live="kind" :label="__('records.kind_label')">
                    @foreach (\App\Features\Aqd\Domain\Enums\ObligationKind::cases() as $kindCase)
                        <flux:select.option value="{{ $kindCase->value }}">{{ __('records.schedule_kind.'.$kindCase->value) }}</flux:select.option>
                    @endforeach
                </flux:select>
                @if (in_array($kind, ['conditional', 'contingent'], true))
                    <flux:textarea wire:model="activationNote" :label="__('records.activation_note_label')" :placeholder="__('records.activation_note_placeholder')" rows="2" />
                @endif
                @if ($kind === 'recurring')
                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:select wire:model="recurrenceFrequency" :label="__('records.recurrence_frequency_label')">
                            @foreach (\App\Features\Aqd\Domain\Enums\RecurrenceFrequency::cases() as $frequencyCase)
                                <flux:select.option value="{{ $frequencyCase->value }}">{{ __('records.recurrence_frequency.'.$frequencyCase->value) }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:input wire:model="recurrenceInterval" type="number" min="1" max="12" :label="__('records.recurrence_interval_label')" />
                        <flux:select wire:model="recurrenceDueAdjustment" :label="__('records.recurrence_adjustment_label')" :description="__('records.recurrence_adjustment_description')">
                            @foreach (\App\Features\Aqd\Domain\Enums\DueAdjustment::cases() as $adjustmentCase)
                                <flux:select.option value="{{ $adjustmentCase->value }}">{{ __('records.recurrence_adjustments.'.$adjustmentCase->value) }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:input wire:model="recurrenceAmount" type="text" inputmode="decimal" :label="__('records.recurrence_amount_label')" placeholder="0.00" />
                        <flux:input wire:model="recurrenceStartOn" type="date" :label="__('records.recurrence_start_label')" />
                        <flux:input wire:model="recurrenceEndOn" type="date" :label="__('records.recurrence_end_label')" />
                    </div>
                @endif
            </div>
        @elseif ($subjectType === \App\Features\Aqd\Domain\Enums\SubjectType::Quantity)
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="quantityName" :label="__('records.what_is_it')" :placeholder="__('records.quantity_name_placeholder')" required />
                <flux:input wire:model="quantityTotal" type="text" inputmode="decimal" :label="__('records.how_many')" placeholder="1" required />
                <flux:input wire:model="quantityUnit" :label="__('records.unit')" :placeholder="__('records.unit_placeholder')" required />
                <label class="flex items-center gap-3 self-end pb-2 text-sm text-zinc-700 dark:text-zinc-200"><input wire:model="isFractionable" type="checkbox" class="rounded border-zinc-300 text-emerald-600" /> {{ __('records.fractions_allowed') }}</label>
            </div>
        @else
            <flux:textarea wire:model="doneCriteria" :label="__('records.completion_meaning')" :placeholder="__('records.completion_placeholder')" rows="3" required />
        @endif
        <details class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" @if ($purpose !== '' || $dueOn || $note !== '') open @endif>
            <summary class="cursor-pointer font-medium">{{ __('today.optional_details') }}</summary>
            <div class="mt-4 space-y-4">
                <flux:input wire:model="purpose" :label="__('records.purpose_label')" :placeholder="__('records.purpose_placeholder')" :description="__('records.purpose_description')" />
                <flux:input wire:model="dueOn" type="date" :label="__('records.due_date')" :description="__('records.optional_due_date')" />
                <flux:textarea wire:model="note" :label="__('records.note')" :placeholder="__('records.optional_context')" rows="4" />
            </div>
        </details>

        <flux:select wire:model.live="visibility" :label="__('records.visibility_question')" required>
            <option value="{{ \App\Features\Aqd\Domain\Enums\RecordVisibility::Shared->value }}">{{ __('records.shared_visibility') }}</option>
            <option value="{{ \App\Features\Aqd\Domain\Enums\RecordVisibility::Private->value }}">{{ __('records.private_visibility') }}</option>
        </flux:select>

        <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
            <flux:button :href="route('records.index', $profile)" wire:navigate variant="ghost">{{ __('records.cancel') }}</flux:button>
            <flux:button type="button" wire:click="saveDraft" wire:loading.attr="disabled" variant="ghost">{{ __('records.save_draft') }}</flux:button>
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" class="w-full sm:w-auto">{{ __('records.save_record') }}</flux:button>
        </div>
    </form>
</div>

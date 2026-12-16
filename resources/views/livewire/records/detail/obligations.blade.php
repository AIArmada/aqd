<section class="app-card rounded-2xl p-5 sm:p-7">
    <div class="flex items-start justify-between gap-4">
        <div>
        <flux:heading size="lg">{{ __('records.record_parts') }}</flux:heading>
        <flux:text class="mt-1">{{ __('records.parts_intro') }}</flux:text>
        </div>
        <x-status-badge :tone="match ($recordStatus) { \App\Features\Aqd\Domain\Enums\ObligationStatus::Settled => 'success', \App\Features\Aqd\Domain\Enums\ObligationStatus::Disputed => 'danger', \App\Features\Aqd\Domain\Enums\ObligationStatus::Paused => 'warning', default => 'info' }" :label="__('records.statuses.'.$recordStatus->value)" />
    </div>
    <div class="mt-5 divide-y divide-zinc-200/80 rounded-xl border border-zinc-200/80 dark:divide-zinc-700/80 dark:border-zinc-700/80">
        @foreach ($obligations as $part)
            <div wire:key="part-{{ $part->id }}" class="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <div class="font-medium">{{ __('records.subjects.'.$part->subject_type->value) }} · {{ __('records.directions.'.$part->direction->value) }}</div>
                    <div class="text-sm text-zinc-500">
                        @if ($part->subject_type === \App\Features\Aqd\Domain\Enums\SubjectType::Money && $part->moneySubject)
                            {{ $part->moneySubject->currency }} {{ __('records.money_subject') }}
                        @elseif ($part->subject_type === \App\Features\Aqd\Domain\Enums\SubjectType::Quantity && $part->quantitySubject)
                            {{ $part->quantitySubject->name }} · {{ $part->quantitySubject->unit }}
                        @elseif ($part->commitmentSubject)
                            {{ $part->commitmentSubject->done_criteria }}
                        @endif
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <x-status-badge :tone="match ($part->status) { \App\Features\Aqd\Domain\Enums\ObligationStatus::Settled => 'success', \App\Features\Aqd\Domain\Enums\ObligationStatus::Disputed => 'danger', \App\Features\Aqd\Domain\Enums\ObligationStatus::Paused => 'warning', default => 'info' }" :label="__('records.statuses.'.$part->status->value)" />
                    @if ($part->status === \App\Features\Aqd\Domain\Enums\ObligationStatus::Settled && $part->closure_reason)
                        <span class="text-xs text-zinc-500">{{ __('records.closure_reasons.'.$part->closure_reason->value) }}</span>
                    @endif
                    @can('update', $record)
                    @if ($part->status === \App\Features\Aqd\Domain\Enums\ObligationStatus::Open)
                        <button type="button" wire:click="pauseObligation('{{ $part->id }}')" wire:loading.attr="disabled" class="text-xs text-amber-700 hover:underline">{{ __('records.pause') }}</button>
                        <button type="button" wire:click="disputeObligation('{{ $part->id }}')" wire:confirm="{{ __('records.dispute_confirm') }}" wire:loading.attr="disabled" class="text-xs text-red-700 hover:underline">{{ __('records.dispute') }}</button>
                    @elseif ($part->status === \App\Features\Aqd\Domain\Enums\ObligationStatus::Paused)
                        <button type="button" wire:click="resumeObligation('{{ $part->id }}')" wire:loading.attr="disabled" class="text-xs text-emerald-700 hover:underline">{{ __('records.resume') }}</button>
                        <button type="button" wire:click="disputeObligation('{{ $part->id }}')" wire:confirm="{{ __('records.dispute_confirm') }}" wire:loading.attr="disabled" class="text-xs text-red-700 hover:underline">{{ __('records.dispute') }}</button>
                    @elseif ($part->status === \App\Features\Aqd\Domain\Enums\ObligationStatus::Disputed)
                        <button type="button" wire:click="resolveDispute('{{ $part->id }}')" wire:loading.attr="disabled" class="text-xs text-emerald-700 hover:underline">{{ __('records.resolve_dispute') }}</button>
                    @endif
                    @endcan
                </div>
            </div>
        @endforeach
    </div>
    @can('update', $record)
        <form wire:submit="addObligation" class="mt-6 space-y-4 border-t border-zinc-200/80 pt-5 dark:border-zinc-700/80">
            <flux:heading size="sm">{{ __('records.add_another_part') }}</flux:heading>
            <div class="grid gap-3 sm:grid-cols-3">
                <flux:select wire:model="partDirection" :label="__('records.direction')">
                    <option value="{{ \App\Features\Aqd\Domain\Enums\Direction::Payable->value }}">{{ __('records.directions.payable') }}</option>
                    <option value="{{ \App\Features\Aqd\Domain\Enums\Direction::Receivable->value }}">{{ __('records.directions.receivable') }}</option>
                </flux:select>
                <flux:select wire:model.live="partSubjectType" :label="__('records.subject')">
                    <option value="{{ \App\Features\Aqd\Domain\Enums\SubjectType::Money->value }}">{{ __('records.subjects.money') }}</option>
                    <option value="{{ \App\Features\Aqd\Domain\Enums\SubjectType::Quantity->value }}">{{ __('records.subjects.quantity') }}</option>
                    <option value="{{ \App\Features\Aqd\Domain\Enums\SubjectType::Commitment->value }}">{{ __('records.subjects.commitment') }}</option>
                </flux:select>
                <flux:input wire:model="partDueOn" type="date" :label="__('records.due_date')" />
            </div>
            @if ($partSubjectType === \App\Features\Aqd\Domain\Enums\SubjectType::Money->value)
                <flux:input wire:model="partAmount" :label="__('records.amount')" inputmode="decimal" placeholder="0.00" />
            @elseif ($partSubjectType === \App\Features\Aqd\Domain\Enums\SubjectType::Quantity->value)
                <div class="grid gap-3 sm:grid-cols-3">
                    <flux:input wire:model="partQuantityName" :label="__('records.what_is_it')" />
                    <flux:input wire:model="partQuantityTotal" :label="__('records.how_many')" inputmode="decimal" />
                    <flux:input wire:model="partQuantityUnit" :label="__('records.unit')" />
                </div>
                <label class="flex items-center gap-3 text-sm"><input wire:model="partIsFractionable" type="checkbox" class="rounded border-zinc-300 text-emerald-600" /> {{ __('records.fractions_allowed') }}</label>
            @else
                <flux:textarea wire:model="partDoneCriteria" :label="__('records.completion_meaning')" rows="2" />
            @endif
            <flux:textarea wire:model="partNote" :label="__('records.part_note')" rows="2" />
            <div class="flex justify-end"><flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('records.add_part') }}</flux:button></div>
        </form>
    @endcan
</section>

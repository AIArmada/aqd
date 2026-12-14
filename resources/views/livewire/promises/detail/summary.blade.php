<section id="promise-summary" class="app-card rounded-2xl p-5 sm:p-7">
    <div class="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <div class="text-sm text-zinc-500">{{ $obligation->subject_type === \App\Features\PromiseTracker\Domain\Enums\SubjectType::Money ? __('promises.current_balance') : __('promises.directions.'.$obligation->direction->value) }}</div>
            @foreach ($positions as $position)
                <div wire:key="position-{{ $position['currency'] }}" class="mt-2">
                    <div class="text-3xl font-semibold tracking-tight">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($position['amount'], $position['currency']) }}</div>
                    <div class="mt-1 text-sm {{ $position['direction'] === \App\Features\PromiseTracker\Domain\Enums\Direction::Receivable ? 'text-cyan-700' : 'text-emerald-700' }}">{{ $position['direction'] ? __('promises.directions.'.$position['direction']->value) : __('promises.statuses.settled') }} · {{ $position['currency'] }}</div>
                </div>
            @endforeach
            @foreach ($balanceBreakdowns as $currency => $breakdown)
                <dl wire:key="breakdown-{{ $currency }}" class="mt-4 grid grid-cols-2 gap-x-6 gap-y-1 text-xs text-zinc-500 sm:grid-cols-3">
                    <div><dt>{{ __('promises.borrowed') }}</dt><dd class="font-medium text-zinc-800 dark:text-zinc-200">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($breakdown['principal_in'], $currency) }}</dd></div>
                    <div><dt>{{ __('promises.charges') }}</dt><dd class="font-medium text-zinc-800 dark:text-zinc-200">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($breakdown['charges_in'], $currency) }}</dd></div>
                    <div><dt>{{ __('promises.net_settled') }}</dt><dd class="font-medium text-zinc-800 dark:text-zinc-200">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($breakdown['settled_total'], $currency) }}</dd></div>
                    <div><dt>{{ __('promises.remaining_principal') }}</dt><dd class="font-medium text-zinc-800 dark:text-zinc-200">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($breakdown['unpaid_principal'], $currency) }}</dd></div>
                    <div><dt>{{ __('promises.remaining_charges') }}</dt><dd class="font-medium text-zinc-800 dark:text-zinc-200">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($breakdown['unpaid_charges'], $currency) }}</dd></div>
                </dl>
            @endforeach
        </div>
        <div class="flex flex-col gap-2 sm:items-end">
            @if ($obligation->due_on)
                <div class="text-sm text-zinc-500">{{ __('promises.final_due', ['date' => $obligation->due_on->format('d M Y')]) }}@if ($hijriDueDates[$obligation->getKey()] ?? null) · {{ $hijriDueDates[$obligation->getKey()] }} {{ __('promises.hijri_suffix') }}@endif</div>
            @endif
            <x-status-badge :tone="match ($obligation->status) { \App\Features\PromiseTracker\Domain\Enums\ObligationStatus::Settled => 'success', \App\Features\PromiseTracker\Domain\Enums\ObligationStatus::Disputed => 'danger', \App\Features\PromiseTracker\Domain\Enums\ObligationStatus::Paused => 'warning', default => 'info' }" :label="__('promises.statuses.'.$obligation->status->value)" />
        </div>
    </div>

    @if ($obligation->subject_type === \App\Features\PromiseTracker\Domain\Enums\SubjectType::Money && $obligation->status !== \App\Features\PromiseTracker\Domain\Enums\ObligationStatus::Settled)
        <div class="mt-6 border-t border-zinc-200/80 pt-5 dark:border-zinc-700/80">
            @can('update', $record)
            <form wire:submit="recordPartial" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,12rem)_minmax(0,12rem)_minmax(0,1fr)_auto] sm:items-end">
                <flux:input wire:model="partialAmount" :label="$settlementLabel" placeholder="0.00" inputmode="decimal" />
                <flux:input wire:model="paymentOccurredOn" type="date" :label="__('promises.date')" required />
                <flux:error name="occurredOn" />
                <flux:input wire:model="movementNote" :label="__('promises.note')" :placeholder="__('promises.optional_note')" />
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('promises.record') }}</flux:button>
            </form>
            <flux:button wire:click="markSettled" wire:confirm="{{ __('promises.settle_confirm') }}" variant="ghost" wire:loading.attr="disabled" class="mt-3">{{ __('promises.mark_settled') }}</flux:button>
            <div class="mt-5 grid gap-3 sm:grid-cols-2">
                <form wire:submit="forgiveBalance" class="flex flex-col gap-2 sm:flex-row sm:items-end">
                    <flux:input wire:model="forgiveAmount" :label="__('promises.forgive_amount')" placeholder="0.00" inputmode="decimal" />
                    <flux:button type="submit" variant="ghost" wire:loading.attr="disabled">{{ __('promises.forgive') }}</flux:button>
                </form>
                <form wire:submit="writeOffBalance" class="flex flex-col gap-2 sm:flex-row sm:items-end">
                    <flux:input wire:model="writeOffAmount" :label="__('promises.write_off_amount')" placeholder="0.00" inputmode="decimal" />
                    <flux:button type="submit" variant="ghost" wire:loading.attr="disabled">{{ __('promises.write_off') }}</flux:button>
                </form>
            </div>
            @endcan
        </div>
    @endif

    @if ($obligation->subject_type === \App\Features\PromiseTracker\Domain\Enums\SubjectType::Quantity && $obligation->quantitySubject && $quantityPosition)
        <div class="mt-6 border-t border-zinc-200/80 pt-5 dark:border-zinc-700/80">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <flux:heading size="lg">{{ $obligation->quantitySubject->name }}</flux:heading>
                    <flux:text class="mt-1">{{ __('promises.quantity_progress', ['returned' => $quantityPosition['returned'], 'total' => $quantityPosition['total'], 'unit' => $obligation->quantitySubject->unit]) }}</flux:text>
                </div>
                <x-status-badge :tone="$obligation->status === \App\Features\PromiseTracker\Domain\Enums\ObligationStatus::Settled ? 'success' : 'info'" :label="__('promises.statuses.'.$obligation->status->value)" />
            </div>
            <div class="mt-4 h-2 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700">
                <div class="h-full rounded-full bg-cyan-600" style="width: {{ min(100, ((float) $quantityPosition['returned'] / max(0.0001, (float) $quantityPosition['total'])) * 100) }}%"></div>
            </div>
            @if ($obligation->status !== \App\Features\PromiseTracker\Domain\Enums\ObligationStatus::Settled)
                @can('update', $record)
                <form wire:submit="recordQuantityReturn" class="mt-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,10rem)_minmax(0,10rem)_minmax(0,1fr)_auto] sm:items-end">
                    <flux:input wire:model="quantityReturn" :label="__('promises.return')" placeholder="0" inputmode="decimal" />
                    <flux:input wire:model="quantityReturnedOn" type="date" :label="__('promises.date')" required />
                    <flux:error name="returnedOn" />
                    <flux:input wire:model="movementNote" :label="__('promises.note')" :placeholder="__('promises.optional_note')" />
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('promises.record') }}</flux:button>
                </form>
                @endcan
            @endif
        </div>
    @endif

    @if ($obligation->subject_type === \App\Features\PromiseTracker\Domain\Enums\SubjectType::Commitment && $obligation->commitmentSubject)
        <div class="mt-6 border-t border-zinc-200/80 pt-5 dark:border-zinc-700/80">
            <flux:heading size="lg">{{ __('promises.completion') }}</flux:heading>
            <blockquote class="mt-3 border-s-2 border-amber-400 ps-4 text-sm text-zinc-700 dark:text-zinc-200">{{ $obligation->commitmentSubject->done_criteria }}</blockquote>
            @if ($obligation->commitmentSubject->completed_at)
                <flux:text class="mt-3">{{ __('promises.completed_on', ['date' => $obligation->commitmentSubject->completed_at->format('d M Y')]) }}{{ $obligation->commitmentSubject->completion_note ? ' · '.$obligation->commitmentSubject->completion_note : '' }}</flux:text>
                @can('update', $record)
                <form wire:submit="reopenCommitment" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                    <flux:input wire:model="reopenReason" :label="__('promises.why_reopen')" :placeholder="__('promises.optional_explanation')" required />
                    <flux:button type="submit" variant="ghost" wire:loading.attr="disabled">{{ __('promises.reopen') }}</flux:button>
                </form>
                @endcan
            @else
                @can('update', $record)
                <form wire:submit="completeCommitment" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                    <flux:input wire:model="completedOn" type="date" :label="__('promises.date')" required />
                    <flux:input wire:model="completionNote" :label="__('promises.note')" :placeholder="__('promises.optional_completion_note')" />
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('promises.mark_complete') }}</flux:button>
                </form>
                @endcan
            @endif
        </div>
    @endif
</section>

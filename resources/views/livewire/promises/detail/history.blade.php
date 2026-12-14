<section id="history" class="app-card overflow-hidden rounded-2xl">
    <div class="border-b border-zinc-200/80 px-5 py-5 dark:border-zinc-700/80">
        <flux:heading size="lg">{{ __('promises.history') }}</flux:heading>
        <flux:text class="mt-1 text-sm">{{ __('promises.history_intro') }}</flux:text>
    </div>
    <div class="divide-y divide-zinc-200/80 dark:divide-zinc-700/80">
        @if ($obligation->subject_type === \App\Features\PromiseTracker\Domain\Enums\SubjectType::Money)
            @forelse ($movements as $movement)
            <div wire:key="movement-{{ $movement->id }}" class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <div class="font-medium">{{ __('promises.money_entries.'.$movement->entry->value) }}</div>
                    <div class="mt-1 text-sm text-zinc-500">{{ $movement->occurred_on->format('d M Y') }}{{ $movement->note ? ' · '.$movement->note : '' }}</div>
                    @if ($movement->status === \App\Features\PromiseTracker\Domain\Enums\MovementStatus::Proposed)
                        <div class="mt-1 text-xs text-amber-700">{{ __('promises.proposed_not_balance') }}</div>
                    @endif
                    @if ($movement->status === \App\Features\PromiseTracker\Domain\Enums\MovementStatus::Voided)
                        <div class="mt-1 text-xs text-red-700">{{ __('promises.voided_reason', ['reason' => $movement->void_reason]) }}</div>
                    @endif
                    @if ($movement->attachments->isNotEmpty())
                        <div class="mt-2 flex flex-wrap gap-2 text-xs">
                            @foreach ($movement->attachments as $attachment)
                                <a href="{{ \Illuminate\Support\Facades\URL::temporarySignedRoute('attachments.download', now()->addMinutes(15), ['profile' => $profile, 'attachment' => $attachment]) }}" class="text-emerald-700 hover:underline">{{ $attachment->original_name }}</a>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-4 sm:text-right">
                    <div class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($movement->amount_minor, $movement->currency) }}</div>
                    @can('update', $record)
                        @if ($evidenceMovementId === (string) $movement->id)
                            <span class="text-xs font-semibold text-emerald-700">{{ __('promises.selected_for_evidence') }}</span>
                        @else
                            <button type="button" wire:click="prepareMovementEvidence('{{ $movement->id }}')" x-on:click="document.getElementById('evidence')?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'start' })" wire:loading.attr="disabled" class="text-xs font-semibold text-emerald-700 hover:underline">{{ __('promises.attach') }}</button>
                        @endif
                    @endcan
                    @if ($movement->status === \App\Features\PromiseTracker\Domain\Enums\MovementStatus::Confirmed)
                        @can('update', $record)
                            <button type="button" wire:click="voidMovement('{{ $movement->id }}')" wire:confirm="{{ __('promises.void_confirm') }}" wire:loading.attr="disabled" class="text-xs font-semibold text-red-700 hover:underline">{{ __('promises.void') }}</button>
                        @endcan
                    @endif
                </div>
            </div>
            @empty
                <div class="px-5 py-8 text-sm text-zinc-500">{{ __('promises.no_movements') }}</div>
            @endforelse
        @elseif ($obligation->subject_type === \App\Features\PromiseTracker\Domain\Enums\SubjectType::Quantity)
            @forelse ($returns as $return)
                <div wire:key="quantity-return-{{ $return->id }}" class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <div class="font-medium">{{ __('promises.returned_quantity', ['quantity' => $return->quantity, 'unit' => $obligation->quantitySubject?->unit]) }}</div>
                        <div class="mt-1 text-sm text-zinc-500">{{ $return->occurred_on->format('d M Y') }}{{ $return->note ? ' · '.$return->note : '' }}</div>
                        @if ($return->status === \App\Features\PromiseTracker\Domain\Enums\MovementStatus::Voided)
                            <div class="mt-1 text-xs text-red-700">{{ __('promises.voided_reason', ['reason' => $return->void_reason]) }}</div>
                        @endif
                        @if ($return->attachments->isNotEmpty())
                            <div class="mt-2 flex flex-wrap gap-2 text-xs">
                                @foreach ($return->attachments as $attachment)
                                    <a href="{{ \Illuminate\Support\Facades\URL::temporarySignedRoute('attachments.download', now()->addMinutes(15), ['profile' => $profile, 'attachment' => $attachment]) }}" class="text-emerald-700 hover:underline">{{ $attachment->original_name }}</a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                    @can('update', $record)
                        @if ($evidenceReturnId === (string) $return->id)
                            <span class="text-xs font-semibold text-emerald-700">{{ __('promises.selected_for_evidence') }}</span>
                        @else
                            <button type="button" wire:click="prepareReturnEvidence('{{ $return->id }}')" x-on:click="document.getElementById('evidence')?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'start' })" wire:loading.attr="disabled" class="text-xs font-semibold text-emerald-700 hover:underline">{{ __('promises.attach') }}</button>
                        @endif
                    @endcan
                </div>
            @empty
                <div class="px-5 py-8 text-sm text-zinc-500">{{ __('promises.no_returns') }}</div>
            @endforelse
        @else
            <div class="px-5 py-8 text-sm text-zinc-500">{{ __('promises.commitment_history') }}</div>
        @endif
    </div>
</section>

<section class="app-card rounded-2xl p-5 sm:p-7">
    <div>
        <flux:heading size="lg">{{ __('promises.activity') }}</flux:heading>
        <flux:text class="mt-1">{{ __('promises.activity_intro') }}</flux:text>
    </div>
    <div class="mt-5 space-y-4">
        @forelse ($activities as $activity)
            <div wire:key="activity-{{ $activity->id }}" class="flex gap-3 text-sm">
                <div class="mt-1 size-2 shrink-0 rounded-full bg-zinc-300 dark:bg-zinc-600"></div>
                <div>
                    <div class="font-medium">{{ \App\Features\PromiseTracker\Domain\ActivityLabels::label($activity->action) }}</div>
                    <div class="mt-1 text-zinc-500">{{ $activity->actor?->name ?? ($activity->actor_user_id === null ? __('promises.system') : __('app.deleted_account')) }} · {{ $activity->occurred_at->format('d M Y, H:i') }}</div>
                </div>
            </div>
        @empty
            <flux:text class="text-sm">{{ __('promises.no_activity') }}</flux:text>
        @endforelse
    </div>
    <flux:text class="mt-5 text-xs text-zinc-500">{{ __('promises.full_history_export') }}</flux:text>
</section>

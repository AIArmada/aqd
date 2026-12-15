@can('update', $record)
    <section id="promise-proposals" class="app-card rounded-2xl p-5 sm:p-7">
        <flux:heading size="lg">{{ __('proposals.title') }}</flux:heading>
        <flux:text class="mt-1">{{ __('proposals.intro') }}</flux:text>

        <form wire:submit="createProposal" class="mt-4 grid gap-3 sm:grid-cols-2">
            <flux:select wire:model.live="proposalKind" :label="__('proposals.kind')">
                @foreach (\App\Features\PromiseTracker\Domain\Enums\ProposalKind::cases() as $kind)
                    <flux:select.option value="{{ $kind->value }}">{{ __('proposals.kinds.'.$kind->value) }}</flux:select.option>
                @endforeach
            </flux:select>
            @include('livewire.promises.detail.proposal-fields')
            <flux:input wire:model="proposalRationale" :label="__('proposals.rationale')" />
            <flux:input wire:model="proposalExpiresDays" :label="__('proposals.expires_days')" inputmode="numeric" />
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" wire:model="proposalSendNow" />
                {{ __('proposals.send') }} {{ __('proposals.title') }}
            </label>
            <div>
                <flux:button type="submit" variant="primary">{{ __('proposals.create') }}</flux:button>
            </div>
        </form>

        <div class="mt-5 space-y-3">
            <flux:heading size="sm">{{ __('proposals.history') }}</flux:heading>
            @forelse ($proposals as $proposal)
                @php($effective = $proposal->effectiveStatus())
                <div class="rounded-xl bg-zinc-50 px-4 py-3 text-sm dark:bg-zinc-900" wire:key="proposal-{{ $proposal->id }}">
                    <div class="font-medium">
                        {{ __('proposals.kinds.'.$proposal->kind->value) }} · {{ __('proposals.statuses.'.$effective->value) }} · {{ __('proposals.version', ['version' => $proposal->version]) }}
                    </div>
                    <div class="mt-1 text-zinc-600 dark:text-zinc-300">
                        {{ __('proposals.from', ['name' => $proposal->originator_name]) }} · {{ __('proposals.expires', ['date' => $proposal->expires_at->format('d M Y')]) }}
                        @if ($proposal->rationale) · {{ $proposal->rationale }} @endif
                    </div>
                    <div class="mt-1 text-zinc-600 dark:text-zinc-300">
                        @if ($proposal->kind->value === 'due_date_extension')
                            {{ __('proposals.terms.due_date_on', ['date' => \Illuminate\Support\Carbon::parse($proposal->terms['due_on'])->format('d M Y')]) }}
                        @elseif ($proposal->kind->value === 'pause')
                            {{ ($proposal->terms['until_on'] ?? null) ? __('proposals.terms.pause_until', ['date' => \Illuminate\Support\Carbon::parse($proposal->terms['until_on'])->format('d M Y')]) : __('proposals.terms.pause_open') }}
                        @elseif ($proposal->kind->value === 'partial_forgiveness')
                            {{ __('proposals.terms.forgive', ['amount' => \App\Features\PromiseTracker\Domain\Money\Money::display((int) $proposal->terms['amount_minor'], (string) $proposal->terms['currency'])]) }}
                        @elseif ($proposal->kind->value === 'revised_instalments')
                            {{ __('proposals.terms.instalments', ['count' => $proposal->terms['count'], 'frequency' => __('proposals.terms.'.$proposal->terms['frequency'])]) }}
                        @elseif ($proposal->kind->value === 'reduced_charge')
                            {{ __('proposals.terms.reduced_charge', ['kind' => __('proposals.charge.kind_values.'.$proposal->terms['kind']), 'rate' => $proposal->terms['rate'] ?? __('proposals.terms.not_set'), 'cap' => isset($proposal->terms['cap_minor']) && $proposal->terms['cap_minor'] !== null ? \App\Features\PromiseTracker\Domain\Money\Money::display((int) $proposal->terms['cap_minor'], (string) $proposal->terms['currency']) : __('proposals.terms.no_cap'), 'total' => isset($proposal->terms['total_payable_minor']) && $proposal->terms['total_payable_minor'] !== null ? \App\Features\PromiseTracker\Domain\Money\Money::display((int) $proposal->terms['total_payable_minor'], (string) $proposal->terms['currency']) : __('proposals.terms.not_set')]) }}
                        @elseif ($proposal->kind->value === 'alternate_settlement')
                            {{ __('proposals.terms.alternate_settlement', ['amount' => \App\Features\PromiseTracker\Domain\Money\Money::display((int) $proposal->terms['amount_minor'], (string) $proposal->terms['currency'])]) }}
                        @elseif ($proposal->kind->value === 'tri_party_settlement')
                            {{ __('proposals.terms.settlement', ['amount' => \App\Features\PromiseTracker\Domain\Money\Money::display((int) $proposal->terms['amount_minor'], (string) $proposal->terms['currency'])]) }}
                        @endif
                    </div>
                    @if ($proposal->kind->value === 'tri_party_settlement' && ($settlementMissing[$proposal->id] ?? []) !== [])
                        <div class="mt-2 space-y-2">
                            <flux:text class="text-sm">{{ __('proposals.settlement_awaiting') }}</flux:text>
                            <flux:input wire:model="proposalConsentNote" :label="__('proposals.settlement_consent_note')" />
                            @foreach ($settlementMissing[$proposal->id] as $missingParty)
                                <flux:button type="button" wire:click="recordSettlementConsentFor('{{ $proposal->id }}', '{{ $missingParty['party_id'] }}')" wire:loading.attr="disabled">{{ __('proposals.settlement_record_consent', ['name' => $missingParty['name']]) }}</flux:button>
                            @endforeach
                        </div>
                    @endif
                    <div class="mt-2 flex flex-wrap gap-2">
                        @if ($effective->value === 'draft' && $proposal->originator_user_id === auth()->id())
                            <flux:button type="button" wire:click="sendProposal('{{ $proposal->id }}')">{{ __('proposals.send') }}</flux:button>
                        @endif
                        @if ($effective->value === 'sent' && $proposal->originator_user_id !== auth()->id())
                            <flux:button type="button" variant="primary" wire:click="acceptProposal('{{ $proposal->id }}')">{{ __('proposals.accept') }}</flux:button>
                            <flux:button type="button" wire:click="declineProposal('{{ $proposal->id }}')">{{ __('proposals.decline') }}</flux:button>
                            <flux:button type="button" wire:click="startCounterProposal('{{ $proposal->id }}')">{{ __('proposals.counter') }}</flux:button>
                        @endif
                        @if ($effective->isOpen() && $proposal->originator_user_id === auth()->id())
                            <flux:button type="button" variant="ghost" wire:click="withdrawProposal('{{ $proposal->id }}')">{{ __('proposals.withdraw') }}</flux:button>
                        @endif
                    </div>
                    @if ($counterForId === $proposal->id)
                        <form wire:submit="submitCounterProposal('{{ $proposal->id }}')" class="mt-3 grid gap-3 sm:grid-cols-2">
                            <flux:select wire:model.live="proposalKind" :label="__('proposals.kind')">
                                @foreach (\App\Features\PromiseTracker\Domain\Enums\ProposalKind::cases() as $kind)
                                    <flux:select.option value="{{ $kind->value }}">{{ __('proposals.kinds.'.$kind->value) }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            @include('livewire.promises.detail.proposal-fields')
                            <flux:input wire:model="proposalRationale" :label="__('proposals.rationale')" />
                            <div>
                                <flux:button type="submit" variant="primary">{{ __('proposals.counter') }}</flux:button>
                            </div>
                        </form>
                    @endif
                </div>
            @empty
                <p class="text-sm text-zinc-500">{{ __('proposals.no_proposals') }}</p>
            @endforelse
        </div>
        <p class="mt-3 text-xs text-zinc-500">{{ __('proposals.legal_note') }}</p>
    </section>
@endcan

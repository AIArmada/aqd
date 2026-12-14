<section class="app-card space-y-5 rounded-2xl p-5 sm:p-7">
    <div>
        <flux:heading size="lg">{{ __('promises.parties') }}</flux:heading>
        <flux:text class="mt-1">{{ __('promises.guarantors_help') }}</flux:text>
    </div>
    <div class="space-y-2">
        @forelse ($guarantors as $guarantor)
            <div wire:key="guarantor-{{ $guarantor->id }}" class="flex items-center justify-between gap-3 rounded-xl border border-zinc-200 px-3 py-2 text-sm dark:border-zinc-700">
                <span>{{ $guarantor->party?->displayName() }}</span>
                @can('update', $record)
                    <button type="button" wire:click="removeGuarantor('{{ $guarantor->id }}')" wire:confirm="{{ __('promises.remove_guarantor_confirm') }}" wire:loading.attr="disabled" class="text-red-700 hover:underline">{{ __('app.remove') }}</button>
                @endcan
            </div>
        @empty
            <flux:text>{{ __('promises.no_guarantors') }}</flux:text>
        @endforelse
    </div>
    @can('update', $record)
        <form wire:submit="addGuarantor" class="grid gap-3 border-t border-zinc-200/80 pt-4 sm:grid-cols-2 dark:border-zinc-700/80">
            <flux:select wire:model="guarantorPartyId" label="{{ __('promises.existing_party') }}">
                <option value="">{{ __('promises.choose_party') }}</option>
                @foreach ($shareParties as $shareParty)
                    <option value="{{ $shareParty->id }}">{{ $shareParty->displayName() }}</option>
                @endforeach
            </flux:select>
            <flux:input wire:model="newGuarantorName" label="{{ __('promises.or_new_guarantor') }}" />
            <div class="sm:col-span-2 sm:flex sm:justify-end"><flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('promises.add_guarantor') }}</flux:button></div>
            @error('partyId')<flux:text class="text-red-700 sm:col-span-2">{{ $message }}</flux:text>@enderror
            @error('partyName')<flux:text class="text-red-700 sm:col-span-2">{{ $message }}</flux:text>@enderror
        </form>
    @endcan
</section>

@foreach ($obligations as $shareObligation)
    @if ($shareObligation->subject_type === \App\Features\PromiseTracker\Domain\Enums\SubjectType::Money && $shareObligation->moneySubject)
        <section wire:key="obligation-shares-{{ $shareObligation->id }}" class="app-card space-y-5 rounded-2xl p-5 sm:p-7">
            <div>
                <flux:heading size="lg">{{ __('promises.obligation_shares') }}</flux:heading>
                <flux:text class="mt-1">{{ $shareObligation->title }} · {{ __('promises.share_amounts_note') }}</flux:text>
            </div>
            @if ($shareObligation->shares->isNotEmpty())
                <div class="space-y-2">
                    @foreach ($shareObligation->shares->sortBy('party_id') as $share)
                        <div class="flex items-center justify-between gap-3 text-sm">
                            <span>{{ $share->party?->displayName() }} · {{ number_format($share->share_bps / 100, 2) }}%</span>
                            <span class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($shareAmounts[$shareObligation->id][$share->party_id] ?? 0, $shareObligation->moneySubject->currency) }}</span>
                        </div>
                    @endforeach
                </div>
            @else
                <flux:text>{{ __('promises.unsplit_primary_party') }}</flux:text>
            @endif
            @can('update', $record)
                <form wire:submit="saveShares('{{ $shareObligation->id }}')" class="space-y-3 border-t border-zinc-200/80 pt-4 dark:border-zinc-700/80">
                    @foreach ($shareRows[$shareObligation->id] ?? [] as $index => $row)
                        <div wire:key="share-row-{{ $shareObligation->id }}-{{ $index }}" class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_10rem_auto] sm:items-end">
                            <flux:select wire:model="shareRows.{{ $shareObligation->id }}.{{ $index }}.partyId" label="{{ __('promises.party') }}" required>
                                <option value="">{{ __('promises.choose_party') }}</option>
                                @foreach ($shareParties as $shareParty)
                                    <option value="{{ $shareParty->id }}">{{ $shareParty->displayName() }}</option>
                                @endforeach
                            </flux:select>
                            <flux:input wire:model="shareRows.{{ $shareObligation->id }}.{{ $index }}.percentage" label="{{ __('promises.share_percent') }}" inputmode="decimal" placeholder="50.00" required />
                            <flux:button type="button" wire:click="removeShareRow('{{ $shareObligation->id }}', {{ $index }})" variant="ghost">{{ __('app.remove') }}</flux:button>
                        </div>
                    @endforeach
                    <div class="flex flex-wrap justify-between gap-3">
                        <div class="flex flex-wrap gap-3">
                            <flux:button type="button" wire:click="addShareRow('{{ $shareObligation->id }}')" variant="ghost">{{ __('promises.add_share') }}</flux:button>
                            <flux:button type="button" wire:click="splitSharesEqually('{{ $shareObligation->id }}')" variant="ghost" wire:loading.attr="disabled">{{ __('promises.split_equally') }}</flux:button>
                        </div>
                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('promises.save_shares') }}</flux:button>
                    </div>
                    @error('shares')<flux:text class="text-red-700">{{ $message }}</flux:text>@enderror
                    @foreach ($shareRows[$shareObligation->id] ?? [] as $index => $row)
                        @error("shareRows.{$shareObligation->id}.{$index}.percentage")<flux:text class="text-red-700">{{ $message }}</flux:text>@enderror
                    @endforeach
                </form>
            @endcan
        </section>
    @endif
@endforeach

@can('createShare', $record)
    <section class="app-card rounded-2xl p-5 sm:p-7">
        <flux:heading size="lg">{{ __('promises.share_this_promise') }}</flux:heading>
        <flux:text class="mt-1">{{ __('promises.share_description') }}</flux:text>

        <form wire:submit="createShare" class="mt-4 grid gap-3 sm:grid-cols-[1fr_auto_auto] sm:items-end">
            <flux:select wire:model="shareRecipientPartyId" :label="__('promises.share_recipient_label')" required>
                <flux:select.option value="">{{ __('promises.share_recipient_none') }}</flux:select.option>
                @foreach ($shareRecipients as $recipient)
                    <flux:select.option value="{{ $recipient['party_id'] }}">{{ $recipient['name'] }}@if ($recipient['is_primary']) · {{ __('promises.share_recipient_primary') }}@endif · {{ $recipient['verification_available'] ? __('promises.share_verification_available', ['email' => $recipient['email_masked']]) : __('promises.share_verification_unavailable') }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input type="date" wire:model="shareExpiresAt" :label="__('promises.share_expires_label')" />
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('promises.create_share_link') }}</flux:button>
        </form>
        @error('recipientPartyId')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        @error('expiresAt')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        @if ($shareUrl !== '')
            <div class="mt-4 break-all rounded-xl bg-zinc-50 p-3 text-sm dark:bg-zinc-900">
                <a href="{{ $shareUrl }}" class="font-medium text-emerald-700 hover:underline">{{ $shareUrl }}</a>
            </div>
        @endif
        @if ($shares->isNotEmpty())
            <div class="mt-4 space-y-2">
                @foreach ($shares as $share)
                    <div wire:key="share-{{ $share->id }}" class="rounded-xl border border-zinc-200 px-3 py-2 text-sm dark:border-zinc-700">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <span>
                                {{ $share->revoked_at ? __('promises.share_status.revoked') : ($share->expires_at->lessThanOrEqualTo(now()) ? __('promises.share_status.expired') : __('promises.share_status.active')) }} · {{ __('promises.created_on', ['date' => $share->created_at->format('d M Y')]) }}
                                @if ($share->recipient_name) · {{ $share->recipient_name }} @endif
                                · {{ __('promises.share_history.verification.'.$share->verification_level->value) }}
                                @if ($share->acknowledged_at) · {{ __('promises.share_history.acknowledged_on', ['date' => $share->acknowledged_at->format('d M Y')]) }} @endif
                                @if ($share->disputed_at) · {{ $share->disputed_resolved_at ? __('promises.share_history.dispute_resolved') : __('promises.share_history.dispute_open') }} @endif
                                · {{ __('promises.share_history.accessed', ['count' => $share->access_count, 'date' => $share->last_accessed_at?->format('d M Y H:i') ?? '—']) }}
                                · {{ $share->recipient_email_snapshot ? __('promises.share_verification_available', ['email' => '•••']) : __('promises.share_verification_unavailable') }}
                            </span>
                            @if (! $share->revoked_at)
                                <button type="button" wire:click="revokeShare('{{ $share->id }}')" wire:confirm="{{ __('promises.confirm_revoke_share') }}" wire:loading.attr="disabled" class="text-red-700 hover:underline">{{ __('promises.revoke') }}</button>
                            @endif
                        </div>
                        @foreach ($share->accountLinks->whereNull('revoked_at') as $accountLink)
                            <div wire:key="share-link-{{ $accountLink->id }}" class="mt-2 flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 pt-2 dark:border-zinc-700">
                                <span>{{ __('promises.share_history.linked_account', ['date' => $accountLink->consented_at->format('d M Y')]) }}</span>
                                <button type="button" wire:click="revokeShareAccountLink('{{ $accountLink->id }}')" wire:confirm="{{ __('promises.confirm_revoke_link') }}" wire:loading.attr="disabled" class="text-red-700 hover:underline">{{ __('promises.revoke_link') }}</button>
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        @endif
    </section>
@endcan

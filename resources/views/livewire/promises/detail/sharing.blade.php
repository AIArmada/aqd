@can('createShare', $record)
    <section class="app-card rounded-2xl p-5 sm:p-7">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <flux:heading size="lg">{{ __('promises.share_this_promise') }}</flux:heading>
                <flux:text class="mt-1">{{ __('promises.share_description') }}</flux:text>
            </div>
            <flux:button wire:click="createShare" variant="primary" wire:loading.attr="disabled">{{ __('promises.create_share_link') }}</flux:button>
        </div>
        @if ($shareUrl !== '')
            <div class="mt-4 break-all rounded-xl bg-zinc-50 p-3 text-sm dark:bg-zinc-900">
                <a href="{{ $shareUrl }}" class="font-medium text-emerald-700 hover:underline">{{ $shareUrl }}</a>
            </div>
        @endif
        @if ($shares->isNotEmpty())
            <div class="mt-4 space-y-2">
                @foreach ($shares as $share)
                    <div wire:key="share-{{ $share->id }}" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 px-3 py-2 text-sm dark:border-zinc-700">
                        <span>
                            {{ $share->revoked_at ? __('promises.share_status.revoked') : ($share->expires_at->lessThanOrEqualTo(now()) ? __('promises.share_status.expired') : __('promises.share_status.active')) }} · {{ __('promises.created_on', ['date' => $share->created_at->format('d M Y')]) }}
                            @if ($share->recipient_name) · {{ $share->recipient_name }} @endif
                            · {{ __('promises.share_history.verification.'.$share->verification_level->value) }}
                            @if ($share->acknowledged_at) · {{ __('promises.share_history.acknowledged_on', ['date' => $share->acknowledged_at->format('d M Y')]) }} @endif
                            @if ($share->disputed_at) · {{ $share->disputed_resolved_at ? __('promises.share_history.dispute_resolved') : __('promises.share_history.dispute_open') }} @endif
                            · {{ __('promises.share_history.accessed', ['count' => $share->access_count, 'date' => $share->last_accessed_at?->format('d M Y H:i') ?? '—']) }}
                        </span>
                        @if (! $share->revoked_at)
                            <button type="button" wire:click="revokeShare('{{ $share->id }}')" wire:confirm="{{ __('promises.confirm_revoke_share') }}" wire:loading.attr="disabled" class="text-red-700 hover:underline">{{ __('promises.revoke') }}</button>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </section>
@endcan

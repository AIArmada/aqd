<div class="mx-auto flex w-full max-w-4xl flex-1 flex-col gap-6">
    <div>
        <a href="{{ route('promises.index', $profile) }}" wire:navigate class="text-sm text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">{{ __('promises.back_to_promises') }}</a>
        <div class="app-eyebrow mt-6">{{ $profile->name }}</div>
        <flux:heading size="xl" class="mt-2 text-3xl tracking-tight">{{ __('app.members_title') }}</flux:heading>
        <flux:text class="mt-2">{{ __('app.members_intro') }}</flux:text>
    </div>
    @if ($latestInvitationLink)
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ __('app.members_invite_link') }} <a class="break-all underline" href="{{ $latestInvitationLink }}">{{ $latestInvitationLink }}</a></div>
    @endif
    <section class="app-card rounded-2xl p-5 sm:p-7">
        <flux:heading size="lg">{{ __('app.members_invite') }}</flux:heading>
        <form wire:submit="invite" class="mt-5 grid gap-3 sm:grid-cols-[minmax(0,1fr)_12rem_auto] sm:items-end">
            <flux:input wire:model="email" type="email" :label="__('Email')" required />
            <flux:select wire:model="role" :label="__('app.members_role')"><option value="{{ \App\Features\PromiseTracker\Domain\Enums\MemberRole::Viewer->value }}">{{ __('app.member_roles.viewer') }}</option><option value="{{ \App\Features\PromiseTracker\Domain\Enums\MemberRole::Editor->value }}">{{ __('app.member_roles.editor') }}</option></flux:select>
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('app.members_invite_action') }}</flux:button>
        </form>
    </section>
    <section class="app-card rounded-2xl p-5 sm:p-7">
        <flux:heading size="lg">{{ __('app.invitation_pending_title') }}</flux:heading>
        <flux:text class="mt-2">{{ __('app.invitation_pending_intro') }}</flux:text>
        <div class="mt-4 space-y-3">
            @forelse ($pendingInvitations as $invite)
                <div wire:key="invite-{{ $invite->id }}" class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 py-3 dark:border-zinc-700">
                    <div class="min-w-0 break-all">
                        <div class="font-medium">{{ $invite->email }}</div>
                        <flux:text>{{ __('app.member_roles.'.$invite->role->value) }} · {{ __('app.invitation_expires', ['date' => $invite->expires_at->timezone($profile->timezone)->format('Y-m-d H:i')]) }}</flux:text>
                    </div>
                    <flux:button wire:click="cancelInvitation('{{ $invite->id }}')" wire:confirm="{{ __('app.invitation_cancel_confirm') }}" wire:loading.attr="disabled" variant="danger">{{ __('app.invitation_cancel') }}</flux:button>
                </div>
            @empty
                <flux:text>{{ __('app.invitation_pending_empty') }}</flux:text>
            @endforelse
            <flux:error name="invite" />
        </div>
    </section>
    <section class="app-card overflow-hidden rounded-2xl">
        <div class="border-b border-zinc-200/80 px-5 py-5 dark:border-zinc-700/80"><flux:heading size="lg">{{ __('app.members_current') }}</flux:heading></div>
        <div class="divide-y divide-zinc-200/80 dark:divide-zinc-700/80">
            @foreach ($members as $member)
                <div wire:key="member-{{ $member->id }}" class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div><div class="font-medium">{{ $member->user->name }}</div><div class="text-sm text-zinc-500">{{ $member->user->email }}</div></div>
                    <div class="flex items-center gap-3">@if ($member->role !== \App\Features\PromiseTracker\Domain\Enums\MemberRole::Owner)<select aria-label="{{ __('app.members_role') }}: {{ $member->user->name }}" wire:change="changeRole('{{ $member->id }}', $event.target.value)" wire:loading.attr="disabled" class="rounded-lg border-zinc-300 bg-transparent text-sm"><option value="{{ \App\Features\PromiseTracker\Domain\Enums\MemberRole::Viewer->value }}" @selected($member->role === \App\Features\PromiseTracker\Domain\Enums\MemberRole::Viewer)>{{ __('app.member_roles.viewer') }}</option><option value="{{ \App\Features\PromiseTracker\Domain\Enums\MemberRole::Editor->value }}" @selected($member->role === \App\Features\PromiseTracker\Domain\Enums\MemberRole::Editor)>{{ __('app.member_roles.editor') }}</option></select><flux:button wire:click="remove('{{ $member->id }}')" wire:confirm="{{ __('app.members_remove_confirm') }}" variant="ghost" wire:loading.attr="disabled">{{ __('app.remove') }}</flux:button>@else<span class="text-sm text-zinc-500">{{ __('app.member_roles.owner') }}</span>@endif</div>
                </div>
            @endforeach
        </div>
    </section>
    <section class="app-card rounded-2xl p-5 sm:p-7">
        <flux:heading size="lg">{{ __('app.ownership_offer_title') }}</flux:heading>
        <flux:text class="mt-2">{{ __('app.ownership_offer_intro') }}</flux:text>
        @if ($ownershipOffer)
            <flux:text class="mt-3">{{ __('app.ownership_offer_pending', ['name' => $ownershipOffer->recipient->user?->name, 'date' => $ownershipOffer->expires_at->toDateString()]) }}</flux:text>
        @endif
        <form wire:submit="offerOwnership" class="mt-5 space-y-3">
            <flux:select wire:model="ownershipRecipient" :label="__('app.ownership_recipient')">
                <option value="">{{ __('app.ownership_recipient_choose') }}</option>
                @foreach ($members as $member)
                    @if ($member->role !== \App\Features\PromiseTracker\Domain\Enums\MemberRole::Owner && $member->accepted_at !== null && $member->user?->hasVerifiedEmail())
                        <option value="{{ $member->id }}">{{ $member->user->name }}</option>
                    @endif
                @endforeach
            </flux:select>
            <flux:input wire:model="ownershipPassword" :label="__('Password')" type="password" autocomplete="current-password" />
            <flux:error name="ownership" />
            <flux:button type="submit" wire:confirm="{{ __('app.ownership_offer_confirm') }}" wire:loading.attr="disabled">{{ __('app.ownership_offer_send') }}</flux:button>
            @if ($ownershipOffer)
                <flux:button type="button" wire:click="cancelOwnership('{{ $ownershipOffer->id }}')" wire:loading.attr="disabled" variant="ghost">{{ __('app.ownership_offer_cancel') }}</flux:button>
            @endif
        </form>
    </section>
</div>

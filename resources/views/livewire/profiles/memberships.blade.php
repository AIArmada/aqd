<div class="mx-auto flex w-full max-w-2xl flex-1 flex-col gap-6">
    <div>
        <flux:heading size="xl">{{ __('app.workspace_memberships') }}</flux:heading>
        <flux:text class="mt-2">{{ __('app.workspace_memberships_intro') }}</flux:text>
    </div>
    @if (session('workspace-left'))
        <div role="status" class="rounded-xl border border-emerald-200 p-4">{{ session('workspace-left') }}</div>
    @endif
    <section class="app-card space-y-4 rounded-2xl p-5">
        @if ($memberships->isNotEmpty())
            <flux:input wire:model="password" :label="__('Password')" type="password" autocomplete="current-password" viewable />
        @endif
        @forelse ($memberships as $membership)
            <div wire:key="membership-{{ $membership->id }}" class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 py-3 dark:border-zinc-700">
                <div class="min-w-0 break-words font-medium">{{ $membership->profile->name }}</div>
                <flux:button wire:click="leave('{{ $membership->id }}')" wire:confirm="{{ __('app.workspace_leave_confirm') }}" wire:loading.attr="disabled" variant="danger">{{ __('app.workspace_leave') }}</flux:button>
            </div>
        @empty
            <flux:text>{{ __('app.workspace_memberships_empty') }}</flux:text>
        @endforelse
        <flux:error name="member" />
        <flux:button :href="route('private-recovery.index')">{{ __('app.private_recovery_title') }}</flux:button>
    </section>
</div>

<x-layouts::auth :title="__('app.invitation_title')">
    <div class="space-y-6">
        <x-auth-header :title="__('app.invitation_title')" :description="__('app.invitation_intro')" />
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:heading size="lg">{{ $invite->profile->name }}</flux:heading>
            <flux:text>{{ __('app.invitation_role', ['role' => __('app.member_roles.'.$invite->role->value)]) }}</flux:text>
        </div>
        <form method="POST" action="{{ route('invitations.accept', ['token' => $token]) }}" class="space-y-4">
            @csrf
            @error('invitation')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
            <flux:button type="submit" variant="primary" class="w-full">{{ __('app.invitation_accept') }}</flux:button>
        </form>
        <flux:button :href="route('home')" variant="ghost" class="w-full">{{ __('Cancel') }}</flux:button>
    </div>
</x-layouts::auth>

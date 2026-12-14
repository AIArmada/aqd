<x-layouts::app :title="__('app.private_recovery_title')">
    <section class="mx-auto max-w-3xl space-y-6">
        <flux:heading size="xl">{{ __('app.private_recovery_title') }}</flux:heading>
        <flux:text>{{ __('app.private_recovery_intro') }}</flux:text>
        <flux:text>{{ __('app.private_recovery_warning') }}</flux:text>

        @error('recovery')
            <flux:text role="alert" class="text-red-600">{{ $message }}</flux:text>
        @enderror
        @error('confirm')
            <flux:text role="alert" class="text-red-600">{{ $message }}</flux:text>
        @enderror

        @forelse ($memberships as $membership)
            <div class="app-card flex flex-wrap items-center justify-between gap-4 rounded-2xl p-5">
                <flux:text>{{ __('app.private_recovery_departed', ['date' => $membership->revoked_at->toDateString()]) }}</flux:text>
                <flux:button :href="route('private-recovery.download', $membership->getKey())">{{ __('app.private_recovery_download') }}</flux:button>
                <form method="POST" action="{{ route('private-recovery.transfer', $membership->getKey()) }}" class="w-full space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    @csrf
                    <flux:text>{{ __('app.private_recovery_transfer_intro') }}</flux:text>
                    <label class="flex items-start gap-2 text-sm">
                        <input type="checkbox" name="confirm" value="1" required class="mt-1 rounded border-zinc-300" />
                        <span>{{ __('app.private_recovery_transfer_confirm') }}</span>
                    </label>
                    <flux:button type="submit" variant="primary">{{ __('app.private_recovery_transfer') }}</flux:button>
                </form>
            </div>
        @empty
            <flux:text>{{ __('app.private_recovery_empty') }}</flux:text>
        @endforelse

        <flux:link :href="route('profile.edit')">{{ __('app.private_recovery_back') }}</flux:link>
    </section>
</x-layouts::app>

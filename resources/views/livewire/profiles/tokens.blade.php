<div class="mx-auto flex w-full max-w-4xl flex-1 flex-col gap-6">
    <div>
        <a href="{{ route('profile-settings.edit', $profile) }}" wire:navigate class="text-sm text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">{{ __('app.token_back') }}</a>
        <div class="app-eyebrow mt-6">{{ $profile->name }}</div>
        <flux:heading size="xl" class="mt-2 text-3xl tracking-tight">{{ __('app.token_title') }}</flux:heading>
        <flux:text class="mt-2">{{ __('app.token_intro', ['days' => \App\Features\PromiseTracker\Models\ApiToken::LIFETIME_DAYS]) }}</flux:text>
    </div>

    @if ($latestPlainToken)
        <section x-data="{ copied: false }" class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-4 text-sm text-amber-950">
            <flux:heading size="sm">{{ __('app.token_secret') }}</flux:heading>
            <flux:text class="mt-1">{{ __('app.token_secret_once') }}</flux:text>
            <div class="mt-3 flex gap-2">
                <code x-ref="secret" class="block min-w-0 flex-1 break-all rounded-lg bg-white/70 p-3 text-xs" data-test="new-token-secret">{{ $latestPlainToken }}</code>
                <button type="button" class="shrink-0 rounded-lg border border-amber-400 px-3 py-2 text-xs font-semibold" @click="navigator.clipboard.writeText($refs.secret.textContent.trim()); copied = true"> <span x-show="!copied">{{ __('app.token_copy') }}</span><span x-show="copied">{{ __('app.token_copied') }}</span></button>
            </div>
        </section>
    @endif

    <section class="app-card rounded-2xl p-5 sm:p-7">
        <flux:heading size="lg">{{ __('app.token_create_heading') }}</flux:heading>
        <form wire:submit="createToken" class="mt-5 space-y-4">
            <flux:input wire:model="name" :label="__('app.token_name')" :placeholder="__('app.token_example')" required />
            <fieldset>
                <legend class="text-sm font-medium text-zinc-800 dark:text-zinc-200">{{ __('app.token_abilities') }}</legend>
                <div class="mt-2 flex flex-wrap gap-4">
                    @foreach ($abilityOptions as $ability)
                        <label class="inline-flex items-center gap-2 text-sm">
                            <input type="checkbox" wire:model="abilities" value="{{ $ability->value }}" class="rounded border-zinc-300" />
                            {{ $ability->value === 'read' ? __('app.token_read') : __('app.token_write') }}
                        </label>
                    @endforeach
                </div>
                @error('abilities')<div role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</div>@enderror
            </fieldset>
            <div class="flex justify-end">
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('app.token_create') }}</flux:button>
            </div>
        </form>
    </section>

    <section class="app-card overflow-hidden rounded-2xl">
        <div class="border-b border-zinc-200/80 px-5 py-5 dark:border-zinc-700/80"><flux:heading size="lg">{{ __('app.token_current') }}</flux:heading></div>
        <div class="divide-y divide-zinc-200/80 dark:divide-zinc-700/80">
            @forelse ($tokens as $token)
                <div wire:key="token-{{ $token->id }}" class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <div class="font-medium">{{ $token->name }}</div>
                        <div class="text-sm text-zinc-500">{{ collect($token->abilities ?? [])->map(fn (string $ability): string => $ability === 'read' ? __('app.token_read') : __('app.token_write'))->join(', ') }} · {{ __('app.token_created', ['date' => $token->created_at->format('d M Y')]) }} · {{ __('app.token_expires', ['date' => $token->expires_at->copy()->setTimezone($profile->timezone)->format('d M Y H:i')]) }}@if (! $token->expires_at->isFuture()) · {{ __('app.token_expired') }}@endif@if ($token->last_used_at) · {{ __('app.token_last_used', ['date' => $token->last_used_at->format('d M Y')]) }}@else · {{ __('app.token_unused') }} @endif</div>
                    </div>
                    <flux:button wire:click="revoke('{{ $token->id }}')" wire:confirm="{{ __('app.token_revoke_question') }}" variant="ghost" wire:loading.attr="disabled">{{ __('app.token_revoke') }}</flux:button>
                </div>
            @empty
                <div class="px-5 py-8 text-sm text-zinc-500">{{ __('app.token_empty') }}</div>
            @endforelse
        </div>
    </section>
</div>

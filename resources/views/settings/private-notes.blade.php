<x-layouts::app :title="__('app.manage_private_notes')">
    <section class="mx-auto max-w-3xl space-y-6">
        <flux:heading size="xl">{{ __('app.manage_private_notes') }}</flux:heading>
        <flux:text>{{ __('app.manage_private_notes_intro') }}</flux:text>
        <flux:button :href="route('private-notes.export')">{{ __('app.export_private_notes') }}</flux:button>
        @if (session('private-note-saved'))
            <flux:text role="status">{{ __('app.private_note_saved') }}</flux:text>
        @endif
        @error('note')
            <flux:text role="alert" class="text-red-600">{{ $message }}</flux:text>
        @enderror
        @error('privateNote')
            <flux:text role="alert" class="text-red-600">{{ $message }}</flux:text>
        @enderror

        @forelse ($notes as $note)
            <form method="POST" action="{{ route('private-notes.update', $note->getKey()) }}" class="app-card space-y-3 rounded-2xl p-5">
                @csrf
                @method('PATCH')
                <flux:heading size="lg">{{ $note->party_label }}</flux:heading>
                @if ($note->party_id === null)
                    <flux:text>{{ __('app.private_note_detached') }}</flux:text>
                @endif
                <label for="note-{{ $note->getKey() }}" class="block text-sm font-medium">{{ __('app.party_private_note') }}</label>
                <textarea id="note-{{ $note->getKey() }}" name="note" maxlength="4000" rows="4" class="w-full rounded-xl border border-zinc-300 p-3 dark:border-zinc-700 dark:bg-zinc-900">{{ $note->note }}</textarea>
                <flux:text>{{ __('app.private_note_clear_help') }}</flux:text>
                <flux:button variant="primary" type="submit">{{ __('app.save_private_note') }}</flux:button>
            </form>
        @empty
            <flux:text>{{ __('app.private_notes_empty') }}</flux:text>
        @endforelse

        {{ $notes->links() }}
        <flux:link :href="route('profile.edit')">{{ __('app.private_recovery_back') }}</flux:link>
    </section>
</x-layouts::app>

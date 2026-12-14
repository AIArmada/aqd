<x-layouts::app.sidebar :title="$title ?? null">
    <flux:main id="main-content" tabindex="-1" class="app-main min-w-0 w-full max-w-full pb-24 lg:pb-0">
        {{ $slot }}
    </flux:main>
</x-layouts::app.sidebar>

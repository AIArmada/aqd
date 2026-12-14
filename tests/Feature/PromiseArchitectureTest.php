<?php

use App\Features\PromiseTracker\FeatureServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

test('promise actions stay independent from the livewire delivery layer', function () {
    foreach (File::allFiles(app_path('Features/PromiseTracker/Actions')) as $file) {
        expect(File::get($file->getPathname()))
            ->not->toContain('App\\Livewire');
    }
});

test('promise views do not write to the database directly', function () {
    foreach (File::allFiles(resource_path('views/livewire')) as $file) {
        expect(File::get($file->getPathname()))
            ->not->toContain('::query(')
            ->not->toContain('->create(')
            ->not->toContain('->save(');
    }
});

test('update actions cannot write ledger identity or amount fields', function () {
    foreach (File::allFiles(app_path('Features/PromiseTracker/Actions')) as $file) {
        if (! str_starts_with($file->getFilename(), 'Update')) {
            continue;
        }

        expect(File::get($file->getPathname()))
            ->not->toContain("'direction'")
            ->not->toContain("'amount'")
            ->not->toContain("'currency'");
    }
});

test('the old top-level promise support namespaces contain no php sources', function () {
    foreach (['Data', 'Enums', 'Queries'] as $directory) {
        $files = File::exists(app_path($directory))
            ? File::files(app_path($directory))
            : [];

        expect(collect($files)->filter(fn ($file): bool => $file->getExtension() === 'php'))->toBeEmpty();
    }
});

test('native provider registration exposes feature routes and commands without a runtime architecture catalog', function () {
    expect(app()->getProvider(FeatureServiceProvider::class))->toBeInstanceOf(FeatureServiceProvider::class)
        ->and(Route::has('today.index'))->toBeTrue()
        ->and(Route::has('promises.show'))->toBeTrue()
        ->and(Artisan::all())->toHaveKeys(['charges:generate-due', 'reminders:send-due', 'support-access:expire'])
        ->and(Artisan::all())->not->toHaveKeys(['platform:cache', 'platform:clear']);
});

test('promise feature registration and resource ownership use the canonical manifest without a runtime Dune dependency', function (): void {
    $manifest = json_decode(File::get(app_path('Features/PromiseTracker/feature.json')), true, 512, JSON_THROW_ON_ERROR);

    expect(array_is_list($manifest['owns']))->toBeTrue()
        ->and($manifest['owns'])->toContain('table:records', 'table:obligations', 'store:private')
        ->and($manifest['exports'])->toContain('FeatureServiceProvider.php')
        ->and(app()->getProvider(FeatureServiceProvider::class))->not->toBeNull();
});

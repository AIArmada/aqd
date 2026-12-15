<?php

use Illuminate\Support\Arr;

test('every application English translation catalogue has equivalent Malay keys', function () {
    $files = glob(lang_path('en/*.php'));
    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $malay = lang_path('ms/'.basename($file));
        expect(is_file($malay))->toBeTrue();

        $english = Arr::dot(require $file);
        $translated = Arr::dot(require $malay);
        $englishKeys = array_keys($english);
        $translatedKeys = array_keys($translated);
        sort($englishKeys);
        sort($translatedKeys);

        expect($translatedKeys)->toBe($englishKeys);

        foreach ($english as $key => $value) {
            if (is_string($value) && trim($value) !== '') {
                expect($translated[$key])->toBeString()->not->toBeEmpty();
            }
        }
    }
});

test('only locales with complete catalogues are shipped', function () {
    $locales = array_values(array_filter(array_map(
        basename(...),
        glob(lang_path('*'), GLOB_ONLYDIR) ?: [],
    )));

    sort($locales);

    expect($locales)->toBe(['en', 'ms']);
});

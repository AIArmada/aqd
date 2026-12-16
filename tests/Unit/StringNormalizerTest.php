<?php

use App\Features\Aqd\Domain\StringNormalizer;

test('string normalization preserves the shared input rules', function () {
    expect(StringNormalizer::trimmed('  Record  '))->toBe('Record')
        ->and(StringNormalizer::optionalTrimmed('  Note  '))->toBe('Note')
        ->and(StringNormalizer::optionalTrimmed(''))->toBeNull()
        ->and(StringNormalizer::uppercaseTrimmed(' myr '))->toBe('MYR')
        ->and(StringNormalizer::lowercase('Example.COM'))->toBe('example.com')
        ->and(StringNormalizer::lowercaseTrimmed(' User@Example.COM '))->toBe('user@example.com');
});

<?php

use App\Features\Aqd\Actions\Data\ObligationSubjectData;
use App\Features\Aqd\Actions\Data\RecordQuantityReturnData;
use App\Features\Aqd\Domain\Enums\SubjectType;
use App\Features\Aqd\Domain\Quantities\QuantityValidator;
use Illuminate\Validation\ValidationException;

test('missing quantity and commitment details are rejected before persistence', function () {
    expect(fn () => ObligationSubjectData::fromInput([
        'subjectType' => SubjectType::Quantity->value,
        'quantityTotal' => '2',
        'quantityUnit' => 'items',
    ], 'MYR'))->toThrow(ValidationException::class)
        ->and(fn () => ObligationSubjectData::fromInput([
            'subjectType' => SubjectType::Commitment->value,
        ], 'MYR'))->toThrow(ValidationException::class);
});

test('quantity inputs preserve exact supported precision and reject overflow and fractional whole items', function () {
    expect(QuantityValidator::positive('99999999999999.9999', 'quantity'))->toBe('99999999999999.9999')
        ->and(fn () => QuantityValidator::positive('100000000000000', 'quantity'))->toThrow(ValidationException::class)
        ->and(fn () => QuantityValidator::positive('1e2', 'quantity'))->toThrow(ValidationException::class)
        ->and(fn () => QuantityValidator::positive('1.5', 'quantity', false))->toThrow(ValidationException::class)
        ->and(fn () => RecordQuantityReturnData::fromInput([
            'quantity' => '100000000000000',
            'returnedOn' => today()->toDateString(),
        ]))->toThrow(ValidationException::class);
});

test('subject validation gives localized feedback in Malay', function () {
    app()->setLocale('ms');

    expect(fn () => ObligationSubjectData::fromInput([
        'subjectType' => SubjectType::Commitment->value,
    ], 'MYR'))->toThrow(ValidationException::class, 'Terangkan kriteria untuk menyelesaikan rekod ini.')
        ->and(fn () => QuantityValidator::positive('0', 'quantity'))->toThrow(ValidationException::class, 'Masukkan kuantiti yang positif.');
});

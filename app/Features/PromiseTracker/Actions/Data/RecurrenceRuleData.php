<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\Enums\DueAdjustment;
use App\Features\PromiseTracker\Domain\Enums\RecurrenceFrequency;
use App\Features\PromiseTracker\Domain\Money\Money;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final readonly class RecurrenceRuleData
{
    private function __construct(
        public RecurrenceFrequency $frequency,
        public int $intervalCount,
        public DueAdjustment $dueAdjustment,
        public int $occurrenceAmountMinor,
        public string $currency,
        public string $startOn,
        public ?string $endOn,
    ) {}

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'recurrenceFrequency' => ['nullable', Rule::enum(RecurrenceFrequency::class)],
            'recurrenceInterval' => ['nullable', 'integer', 'between:1,12'],
            'recurrenceDueAdjustment' => ['nullable', Rule::enum(DueAdjustment::class)],
            'recurrenceAmount' => ['nullable', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'recurrenceStartOn' => ['nullable', 'date'],
            'recurrenceEndOn' => ['nullable', 'date'],
        ];
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input, string $currency): self
    {
        /** @var array{recurrenceFrequency: string, recurrenceInterval: int|string, recurrenceDueAdjustment?: string|null, recurrenceAmount: string, recurrenceStartOn: string, recurrenceEndOn?: string|null} $validated */
        $validated = Validator::make($input, [
            'recurrenceFrequency' => ['required', Rule::enum(RecurrenceFrequency::class)],
            'recurrenceInterval' => ['required', 'integer', 'between:1,12'],
            'recurrenceDueAdjustment' => ['nullable', Rule::enum(DueAdjustment::class)],
            'recurrenceAmount' => ['required', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'recurrenceStartOn' => ['required', 'date'],
            'recurrenceEndOn' => ['nullable', 'date', 'after_or_equal:recurrenceStartOn'],
        ])->validate();

        try {
            $money = Money::parseMajor((string) $validated['recurrenceAmount'], $currency);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['recurrenceAmount' => $exception->getMessage()]);
        }

        if ($money->amountMinor <= 0) {
            throw ValidationException::withMessages(['recurrenceAmount' => 'Enter a positive amount.']);
        }

        return new self(
            RecurrenceFrequency::from((string) $validated['recurrenceFrequency']),
            (int) $validated['recurrenceInterval'],
            isset($validated['recurrenceDueAdjustment']) && $validated['recurrenceDueAdjustment'] !== ''
                ? DueAdjustment::from((string) $validated['recurrenceDueAdjustment'])
                : DueAdjustment::None,
            $money->amountMinor,
            $money->currency,
            (string) $validated['recurrenceStartOn'],
            isset($validated['recurrenceEndOn']) ? (string) $validated['recurrenceEndOn'] : null,
        );
    }
}

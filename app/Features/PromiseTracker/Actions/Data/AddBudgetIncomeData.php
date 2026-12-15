<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\Money\Money;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class AddBudgetIncomeData
{
    private function __construct(public string $occurredOn, public int $amountMinor, public ?string $label) {}

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'occurredOn' => ['required', 'date'],
            'amount' => ['required', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'label' => ['nullable', 'string', 'max:120'],
        ];
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input, string $currency): self
    {
        $validated = Validator::make($input, self::rules())->validate();

        try {
            $amount = Money::parseMajor((string) $validated['amount'], $currency)->amountMinor;
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['amount' => $exception->getMessage()]);
        }

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => __('plans.income_amount_positive')]);
        }

        $label = isset($validated['label']) ? trim((string) $validated['label']) : '';

        return new self((string) $validated['occurredOn'], $amount, $label === '' ? null : $label);
    }
}

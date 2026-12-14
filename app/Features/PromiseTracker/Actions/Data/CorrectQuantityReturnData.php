<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\Quantities\QuantityValidator;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class CorrectQuantityReturnData
{
    private function __construct(
        public string $quantity,
        public string $returnedOn,
        public ?string $note,
        public string $reason,
    ) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'quantity' => ['required', 'string', 'regex:/^\d+(?:\.\d{1,4})?$/'],
            'returnedOn' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:4000'],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(array $input): self
    {
        /** @var array{quantity:string, returnedOn:string, note:string|null, reason:string} $validated */
        $validated = Validator::make($input, self::rules())->validate();
        $quantity = QuantityValidator::positive($validated['quantity'], 'quantity');
        $reason = StringNormalizer::trimmed($validated['reason']);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('Enter a reason for correcting this return.')]);
        }

        return new self(
            $quantity,
            $validated['returnedOn'],
            StringNormalizer::optionalTrimmed($validated['note'] ?? null),
            $reason,
        );
    }
}

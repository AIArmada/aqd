<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\Quantities\QuantityValidator;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;

final readonly class RecordQuantityReturnData
{
    private function __construct(
        public string $quantity,
        public string $returnedOn,
        public ?string $note,
    ) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'quantity' => ['required', 'string', 'regex:/^\d+(?:\.\d{1,4})?$/'],
            'returnedOn' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(array $input): self
    {
        /** @var array{quantity:string, returnedOn:string, note:string|null} $validated */
        $validated = Validator::make($input, self::rules())->validate();

        return new self(
            QuantityValidator::positive($validated['quantity'], 'quantity'),
            $validated['returnedOn'],
            StringNormalizer::optionalTrimmed($validated['note'] ?? null),
        );
    }
}

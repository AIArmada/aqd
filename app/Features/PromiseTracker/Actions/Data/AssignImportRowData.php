<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;

final readonly class AssignImportRowData
{
    private function __construct(
        public ?string $obligationId,
        public ?string $entry,
        public ?string $amount,
        public ?string $occurredOn,
        public ?string $currency,
        public ?string $description,
        public ?string $partyName,
        public ?string $direction,
    ) {}

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{obligationId?: string|null, entry?: string|null, amount?: string|null, occurredOn?: string|null, currency?: string|null, description?: string|null, partyName?: string|null, direction?: string|null} $validated */
        $validated = Validator::make($input, [
            'obligationId' => ['nullable', 'uuid'],
            'entry' => ['nullable', 'string', 'in:payment,collection'],
            'amount' => ['nullable', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'occurredOn' => ['nullable', 'date_format:Y-m-d'],
            'currency' => ['nullable', 'string', 'size:3'],
            'description' => ['nullable', 'string', 'max:4000'],
            'partyName' => ['nullable', 'string', 'max:255'],
            'direction' => ['nullable', 'string', 'in:payable,receivable'],
        ])->validate();

        return new self(
            $validated['obligationId'] ?? null,
            $validated['entry'] ?? null,
            StringNormalizer::optionalTrimmed($validated['amount'] ?? null),
            $validated['occurredOn'] ?? null,
            filled($validated['currency'] ?? null) ? StringNormalizer::uppercaseTrimmed((string) $validated['currency']) : null,
            StringNormalizer::optionalTrimmed($validated['description'] ?? null),
            StringNormalizer::optionalTrimmed($validated['partyName'] ?? null),
            $validated['direction'] ?? null,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\Enums\CaptureSource;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;

final readonly class CaptureItemData
{
    /** @param array<string, string> $fieldProvenance */
    private function __construct(
        public CaptureSource $source,
        public ?string $partyName,
        public ?string $amount,
        public ?string $currency,
        public ?string $occurredOn,
        public ?string $direction,
        public ?string $description,
        public ?string $externalReference,
        public array $fieldProvenance = [],
    ) {}

    /** @return list<string> */
    public function unknowns(): array
    {
        $unknowns = [];
        if ($this->partyName === null) {
            $unknowns[] = 'party';
        }
        if ($this->amount === null || $this->currency === null) {
            $unknowns[] = 'amount';
        }
        if ($this->currency === null) {
            $unknowns[] = 'currency';
        }
        if ($this->occurredOn === null) {
            $unknowns[] = 'date';
        }
        if ($this->direction === null) {
            $unknowns[] = 'direction';
        }
        if ($this->description === null) {
            $unknowns[] = 'subject';
        }

        return $unknowns;
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{source?: string, partyName?: string|null, amount?: string|null, currency?: string|null, occurredOn?: string|null, direction?: string|null, description?: string|null, externalReference?: string|null, fieldProvenance?: array<string, string>|null} $validated */
        $validated = Validator::make($input, [
            'source' => ['nullable', 'string', 'in:manual,voice,image,pdf,statement'],
            'partyName' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'currency' => ['nullable', 'string', 'size:3'],
            'occurredOn' => ['nullable', 'date_format:Y-m-d'],
            'direction' => ['nullable', 'string', 'in:payable,receivable'],
            'description' => ['nullable', 'string', 'max:4000'],
            'externalReference' => ['nullable', 'string', 'max:255'],
            'fieldProvenance' => ['nullable', 'array'],
            'fieldProvenance.*' => ['string', 'in:manual,extracted_text,extracted_pdf,manual_review'],
        ])->validate();

        return new self(
            CaptureSource::tryFrom($validated['source'] ?? 'manual') ?? CaptureSource::Manual,
            StringNormalizer::optionalTrimmed($validated['partyName'] ?? null),
            StringNormalizer::optionalTrimmed($validated['amount'] ?? null),
            filled($validated['currency'] ?? null) ? StringNormalizer::uppercaseTrimmed((string) $validated['currency']) : null,
            $validated['occurredOn'] ?? null,
            $validated['direction'] ?? null,
            StringNormalizer::optionalTrimmed($validated['description'] ?? null),
            StringNormalizer::optionalTrimmed($validated['externalReference'] ?? null),
            is_array($validated['fieldProvenance'] ?? null) ? $validated['fieldProvenance'] : [],
        );
    }
}

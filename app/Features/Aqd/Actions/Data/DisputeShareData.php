<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Data;

use App\Features\Aqd\Domain\Enums\DisputeAspect;
use App\Features\Aqd\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class DisputeShareData
{
    private function __construct(
        public string $name,
        public string $obligationId,
        public string $disputeHash,
        public ?string $note,
        public DisputeAspect $aspect,
        public ?string $claimedAmount,
        public ?string $claimedOn,
    ) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'obligationId' => ['required', 'uuid'],
            'disputeHash' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'note' => ['nullable', 'string', 'max:2000'],
            'aspect' => ['required', 'string', 'in:obligation,amount,date,terms'],
            'claimedAmount' => ['required_if:aspect,amount', 'nullable', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'claimedOn' => ['required_if:aspect,date', 'nullable', 'date'],
        ];
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{name: string, obligationId: string, disputeHash: string, note?: string|null, aspect: string, claimedAmount?: string|null, claimedOn?: string|null} $validated */
        $validated = Validator::make($input, self::rules())->validate();
        $name = StringNormalizer::trimmed($validated['name']);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Enter your name to dispute this record.']);
        }

        return new self(
            $name,
            $validated['obligationId'],
            $validated['disputeHash'],
            StringNormalizer::optionalTrimmed($validated['note'] ?? null),
            DisputeAspect::from($validated['aspect']),
            StringNormalizer::optionalTrimmed($validated['claimedAmount'] ?? null),
            StringNormalizer::optionalTrimmed($validated['claimedOn'] ?? null),
        );
    }
}

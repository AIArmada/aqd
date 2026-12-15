<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class RecordSettlementConsentData
{
    private function __construct(public string $partyId, public string $note) {}

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'partyId' => ['required', 'uuid'],
            'note' => ['required', 'string', 'max:2000'],
        ];
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{partyId: string, note: string} $validated */
        $validated = Validator::make($input, self::rules())->validate();
        $note = StringNormalizer::trimmed((string) $validated['note']);

        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'Record how and when this party consented.']);
        }

        return new self(strtolower((string) $validated['partyId']), $note);
    }
}

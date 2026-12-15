<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class LegacyAccessRequestData
{
    private function __construct(public string $reason, public string $proofReference) {}

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{reason: string, proofReference: string} $validated */
        $validated = Validator::make($input, [
            'reason' => ['required', 'string', 'max:2000'],
            'proofReference' => ['required', 'string', 'max:255'],
        ])->validate();

        $reason = StringNormalizer::trimmed($validated['reason']);
        $proof = StringNormalizer::trimmed($validated['proofReference']);
        if ($reason === '' || $proof === '') {
            throw ValidationException::withMessages(['proofReference' => 'Describe the reason and the documented authorization reference (for example a court, notary or executor reference). A nomination alone is not authorization.']);
        }

        return new self($reason, $proof);
    }
}

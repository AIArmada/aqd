<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use Illuminate\Support\Facades\Validator;

final readonly class ShareVerificationData
{
    private function __construct(public string $code) {}

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{code: string} $validated */
        $validated = Validator::make($input, [
            'code' => ['required', 'string', 'digits:6'],
        ])->validate();

        return new self($validated['code']);
    }
}

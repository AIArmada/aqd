<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class LinkShareAccountData
{
    private function __construct(public bool $consented) {}

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{consent?: mixed} $validated */
        $validated = Validator::make($input, [
            'consent' => ['required', 'accepted'],
        ])->validate();

        if (! filter_var($validated['consent'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw ValidationException::withMessages(['consent' => 'Confirm to link this invitation to your account.']);
        }

        return new self(true);
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class ShareProposalResponseData
{
    private function __construct(public string $name) {}

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{name?: string} $validated */
        $validated = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
        ])->validate();

        $name = StringNormalizer::trimmed((string) ($validated['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Enter your name.']);
        }

        return new self($name);
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class NominateTrustedContactData
{
    private function __construct(public string $name, public string $email) {}

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{name: string, email: string} $validated */
        $validated = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
        ])->validate();

        $name = StringNormalizer::trimmed($validated['name']);
        $email = StringNormalizer::lowercaseTrimmed($validated['email']);
        if ($name === '' || $email === '') {
            throw ValidationException::withMessages(['email' => 'Enter the trusted person name and email.']);
        }

        return new self($name, $email);
    }
}

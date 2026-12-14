<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class DisputeShareData
{
    private function __construct(public string $name, public string $obligationId, public string $agreementHash, public ?string $note) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'obligationId' => ['required', 'uuid'],
            'agreementHash' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{name: string, obligationId: string, agreementHash: string, note?: string|null} $validated */
        $validated = Validator::make($input, self::rules())->validate();
        $name = StringNormalizer::trimmed($validated['name']);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Enter your name to dispute this promise.']);
        }

        return new self($name, $validated['obligationId'], $validated['agreementHash'], StringNormalizer::optionalTrimmed($validated['note'] ?? null));
    }
}

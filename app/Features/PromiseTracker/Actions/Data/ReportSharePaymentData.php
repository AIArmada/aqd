<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class ReportSharePaymentData
{
    private function __construct(
        public string $name,
        public string $obligationId,
        public string $amount,
        public string $occurredOn,
        public ?string $reference,
        public ?string $note,
        public string $financialHash,
    ) {}

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{name: string, obligationId: string, amount: string, occurredOn: string, reference?: string|null, note?: string|null, financialHash: string} $validated */
        $validated = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'obligationId' => ['required', 'uuid'],
            'amount' => ['required', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'occurredOn' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
            'financialHash' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
        ])->validate();

        $name = StringNormalizer::trimmed($validated['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Enter your name to report a payment.']);
        }

        return new self(
            $name,
            $validated['obligationId'],
            $validated['amount'],
            $validated['occurredOn'],
            StringNormalizer::optionalTrimmed($validated['reference'] ?? null),
            StringNormalizer::optionalTrimmed($validated['note'] ?? null),
            $validated['financialHash'],
        );
    }
}

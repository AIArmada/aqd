<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use Illuminate\Support\Facades\Validator;

final readonly class AllocateCaptureRowData
{
    /** @param list<array{obligationId: string, amount: string, entry: ?string}> $allocations */
    private function __construct(
        public array $allocations,
        public ?string $note,
    ) {}

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{allocations: list<array{obligationId: string, amount: string, entry?: string|null}>, note?: string|null} $validated */
        $validated = Validator::make($input, [
            'allocations' => ['required', 'array', 'min:2', 'max:20'],
            'allocations.*.obligationId' => ['required', 'uuid'],
            'allocations.*.amount' => ['required', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'allocations.*.entry' => ['nullable', 'string', 'in:payment,collection'],
            'note' => ['nullable', 'string', 'max:2000'],
        ])->validate();

        $allocations = [];
        foreach ($validated['allocations'] as $allocation) {
            $allocations[] = [
                'obligationId' => $allocation['obligationId'],
                'amount' => $allocation['amount'],
                'entry' => $allocation['entry'] ?? null,
            ];
        }

        return new self($allocations, $validated['note'] ?? null);
    }
}

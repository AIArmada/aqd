<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;

final readonly class CompleteCommitmentData
{
    private function __construct(
        public ?string $note,
        public ?string $completedOn,
    ) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'note' => ['nullable', 'string', 'max:4000'],
            'completedOn' => ['sometimes', 'required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(array $input): self
    {
        $validated = Validator::make($input, self::rules())->validate();
        $note = StringNormalizer::optionalTrimmed($validated['note'] ?? null);

        return new self($note, $validated['completedOn'] ?? null);
    }
}

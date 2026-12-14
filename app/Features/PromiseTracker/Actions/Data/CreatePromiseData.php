<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final readonly class CreatePromiseData
{
    private function __construct(
        public string $partyName,
        public ?string $purpose,
        public ?string $partyId,
        public Direction $direction,
        public ?string $dueOn,
        public ?string $note,
        public PromiseSubjectData $subject,
        public RecordVisibility $visibility,
    ) {}

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'partyName' => ['required', 'string', 'max:255'],
            'purpose' => ['nullable', 'string', 'max:255'],
            'partyId' => ['nullable', 'uuid'],
            'direction' => ['required', Rule::enum(Direction::class)],
            'dueOn' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:4000'],
            'visibility' => ['required', Rule::enum(RecordVisibility::class)],
            ...PromiseSubjectData::rules(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(array $input, string $currency): self
    {
        $validated = Validator::make($input + [
            'subjectType' => SubjectType::Money->value,
            'visibility' => RecordVisibility::Private->value,
        ], self::rules())->validate();
        $partyName = StringNormalizer::trimmed((string) $validated['partyName']);
        $purpose = StringNormalizer::optionalTrimmed($validated['purpose'] ?? null);

        if ($partyName === '') {
            throw ValidationException::withMessages(['partyName' => __('Enter a person or organisation.')]);
        }

        return new self(
            $partyName,
            $purpose,
            $validated['partyId'] ?? null,
            Direction::fromRequest($validated['direction']),
            $validated['dueOn'] ?? null,
            StringNormalizer::optionalTrimmed($validated['note'] ?? null),
            PromiseSubjectData::fromInput($validated, $currency),
            RecordVisibility::from((string) $validated['visibility']),
        );
    }
}

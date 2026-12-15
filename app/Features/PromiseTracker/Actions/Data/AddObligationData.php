<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final readonly class AddObligationData
{
    private function __construct(
        public Direction $direction,
        public ?string $dueOn,
        public ?string $note,
        public PromiseSubjectData $subject,
        public ?string $title = null,
        public ?ObligationKind $kind = null,
        public ?string $parentObligationId = null,
        public ?int $occurrenceSequence = null,
    ) {}

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'direction' => ['required', Rule::enum(Direction::class)],
            'dueOn' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:4000'],
            'title' => ['nullable', 'string', 'max:255'],
            'kind' => ['nullable', Rule::enum(ObligationKind::class)],
            'parentObligationId' => ['nullable', 'uuid'],
            'occurrenceSequence' => ['nullable', 'integer', 'min:1'],
            ...PromiseSubjectData::rules(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(array $input, string $currency): self
    {
        $validated = Validator::make($input + ['subjectType' => SubjectType::Money->value], self::rules())->validate();

        return new self(
            Direction::fromRequest($validated['direction']),
            $validated['dueOn'] ?? null,
            StringNormalizer::optionalTrimmed($validated['note'] ?? null),
            PromiseSubjectData::fromInput($validated, $currency),
            StringNormalizer::optionalTrimmed($validated['title'] ?? null),
            isset($validated['kind']) ? ObligationKind::from((string) $validated['kind']) : null,
            isset($validated['parentObligationId']) ? strtolower((string) $validated['parentObligationId']) : null,
            isset($validated['occurrenceSequence']) ? (int) $validated['occurrenceSequence'] : null,
        );
    }

    public static function occurrence(
        Direction $direction,
        string $title,
        string $dueOn,
        PromiseSubjectData $subject,
        string $parentObligationId,
        int $occurrenceSequence,
    ): self {
        return new self($direction, $dueOn, null, $subject, $title, ObligationKind::Fixed, $parentObligationId, $occurrenceSequence);
    }
}

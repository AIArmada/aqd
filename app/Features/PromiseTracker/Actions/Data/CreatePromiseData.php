<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Obligations\ObligationTemplates;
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
        public ObligationKind $kind,
        public ?string $activationNote,
        public ?RecurrenceRuleData $recurrence,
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
            'template' => ['nullable', 'string', Rule::in(ObligationTemplates::keys())],
            'kind' => ['nullable', Rule::enum(ObligationKind::class)],
            'activationNote' => ['nullable', 'string', 'max:4000'],
            ...PromiseSubjectData::rules(),
            ...RecurrenceRuleData::rules(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(array $input, string $currency): self
    {
        $templateKey = $input['template'] ?? null;
        if ($templateKey !== null && $templateKey !== '') {
            $template = ObligationTemplates::find((string) $templateKey);
            if ($template === null) {
                throw ValidationException::withMessages(['template' => __('promises.template_invalid')]);
            }
            $input = ObligationTemplates::applyToInput((string) $templateKey, $input);
        }

        $validated = Validator::make($input + [
            'subjectType' => SubjectType::Money->value,
            'visibility' => RecordVisibility::Private->value,
        ], self::rules())->validate();
        $partyName = StringNormalizer::trimmed((string) $validated['partyName']);
        $purpose = StringNormalizer::optionalTrimmed($validated['purpose'] ?? null);

        if ($partyName === '') {
            throw ValidationException::withMessages(['partyName' => __('Enter a person or organisation.')]);
        }

        $kind = isset($validated['kind']) ? ObligationKind::from((string) $validated['kind']) : ObligationKind::Fixed;
        $subject = PromiseSubjectData::fromInput($validated, $currency);
        if ($kind === ObligationKind::Recurring && $subject->type !== SubjectType::Money) {
            throw ValidationException::withMessages(['kind' => 'Recurring schedules support money promises only.']);
        }

        return new self(
            $partyName,
            $purpose,
            $validated['partyId'] ?? null,
            Direction::fromRequest($validated['direction']),
            $validated['dueOn'] ?? null,
            StringNormalizer::optionalTrimmed($validated['note'] ?? null),
            $subject,
            RecordVisibility::from((string) $validated['visibility']),
            $kind,
            $kind->requiresActivation() ? StringNormalizer::optionalTrimmed($validated['activationNote'] ?? null) : null,
            $kind === ObligationKind::Recurring ? RecurrenceRuleData::fromInput($validated, $currency) : null,
        );
    }
}

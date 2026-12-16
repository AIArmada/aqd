<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Data;

use App\Features\Aqd\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class UpdateRecordDetailsData
{
    private function __construct(
        public string $recordId,
        public ?string $obligationId,
        public string $title,
        public ?string $dueOn,
    ) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'recordId' => ['required', 'uuid'],
            'obligationId' => ['nullable', 'uuid'],
            'title' => ['required', 'string', 'max:255'],
            'dueOn' => ['nullable', 'date'],
        ];
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        $input = [
            'recordId' => $input['recordId'] ?? $input['record_id'] ?? null,
            'obligationId' => $input['obligationId'] ?? $input['obligation_id'] ?? null,
            'title' => $input['title'] ?? null,
            'dueOn' => $input['dueOn'] ?? $input['due_on'] ?? null,
        ];
        $validated = Validator::make($input, self::rules())->validate();
        $title = StringNormalizer::trimmed((string) $validated['title']);

        if ($title === '') {
            throw ValidationException::withMessages(['title' => 'Enter a record title.']);
        }

        return new self(
            (string) $validated['recordId'],
            $validated['obligationId'] !== null ? (string) $validated['obligationId'] : null,
            $title,
            $validated['dueOn'] !== null ? (string) $validated['dueOn'] : null,
        );
    }
}

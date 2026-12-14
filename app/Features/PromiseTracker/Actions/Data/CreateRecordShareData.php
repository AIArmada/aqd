<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

final readonly class CreateRecordShareData
{
    public const int MAX_LIFETIME_DAYS = 30;

    private function __construct(public Carbon $expiresAt, public ?string $recipientPartyId) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'expiresAt' => ['nullable', 'date', 'after:now', 'before_or_equal:'.now()->addDays(self::MAX_LIFETIME_DAYS)->toIso8601String()],
            'recipientPartyId' => ['nullable', 'uuid'],
        ];
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{expiresAt?: string|null, recipientPartyId?: string|null} $validated */
        $validated = Validator::make($input, self::rules())->validate();

        return new self(
            isset($validated['expiresAt']) ? Carbon::parse($validated['expiresAt']) : Carbon::now()->addDays(7),
            $validated['recipientPartyId'] ?? null,
        );
    }
}

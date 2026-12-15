<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class SetObligationSharesData
{
    /** @param list<array{partyId: string, shareBps: int|null, fixedAmount: string|null}> $shares */
    private function __construct(public array $shares) {}

    public function isFixed(): bool
    {
        foreach ($this->shares as $share) {
            if ($share['fixedAmount'] !== null) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'shares' => ['present', 'array'],
            'shares.*.partyId' => ['required', 'uuid'],
            'shares.*.shareBps' => ['nullable', 'integer', 'between:1,10000'],
            'shares.*.fixedAmount' => ['nullable', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
        ];
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{shares: list<array{partyId: string, shareBps?: int|string|null, fixedAmount?: string|null}>} $validated */
        $validated = Validator::make($input, self::rules())->validate();
        $shares = array_map(static function (array $share): array {
            $fixedRaw = $share['fixedAmount'] ?? null;

            return [
                'partyId' => strtolower($share['partyId']),
                'shareBps' => ($share['shareBps'] ?? null) === null ? null : (int) $share['shareBps'],
                'fixedAmount' => $fixedRaw === null || trim((string) $fixedRaw) === '' ? null : trim((string) $fixedRaw),
            ];
        }, $validated['shares']);

        $partyIds = array_column($shares, 'partyId');
        if (count($partyIds) !== count(array_unique($partyIds))) {
            throw ValidationException::withMessages(['shares' => __('promises.share_party_duplicate')]);
        }

        $modes = [];
        foreach ($shares as $share) {
            if (($share['shareBps'] === null) === ($share['fixedAmount'] === null)) {
                throw ValidationException::withMessages(['shares' => __('promises.share_mode_mixed')]);
            }
            $modes[] = $share['fixedAmount'] !== null;
        }

        if (count(array_unique($modes)) > 1) {
            throw ValidationException::withMessages(['shares' => __('promises.share_mode_mixed')]);
        }

        return new self($shares);
    }
}

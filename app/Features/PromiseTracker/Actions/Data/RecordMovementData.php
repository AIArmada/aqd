<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class RecordMovementData
{
    /**
     * @param  array<string, mixed>|null  $calculation
     */
    private function __construct(
        public int $amountMinor,
        public string $currency,
        public ?MoneyEntry $entry,
        public string $occurredOn,
        public ?string $note,
        public bool $allowOverpayment = false,
        public ?array $calculation = null,
        public string $activityAction = 'money_movement_recorded',
        public ?string $sourceReference = null,
        public ?string $attributedPartyId = null,
    ) {}

    public function withAttributedParty(string $partyId): self
    {
        return new self(
            $this->amountMinor,
            $this->currency,
            $this->entry,
            $this->occurredOn,
            $this->note,
            $this->allowOverpayment,
            $this->calculation,
            $this->activityAction,
            $this->sourceReference,
            strtolower($partyId),
        );
    }

    /** @return array<string, array<int, string>> */
    public static function settlementRules(): array
    {
        return [
            'amount' => ['required', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'note' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function settlementFromInput(array $input, string $currency, string $occurredOn): self
    {
        /** @var array{amount:string, note?:string|null, occurredOn?:string} $validated */
        $validated = Validator::make($input, self::settlementRules() + [
            'occurredOn' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:'.$occurredOn],
        ])->validate();

        try {
            $money = Money::parseMajor($validated['amount'], $currency);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['amount' => __($exception->getMessage())]);
        }

        if ($money->amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => __('Enter a positive amount.')]);
        }

        return self::settlement(
            $money->amountMinor,
            $money->currency,
            $validated['occurredOn'] ?? $occurredOn,
            StringNormalizer::optionalTrimmed($validated['note'] ?? null),
        );
    }

    public static function opening(int $amountMinor, string $currency, string $occurredOn, ?string $note = null): self
    {
        return new self($amountMinor, $currency, MoneyEntry::OpeningBalance, $occurredOn, $note);
    }

    /** @param array<string, mixed>|null $calculation */
    public static function confirmed(
        int $amountMinor,
        string $currency,
        MoneyEntry $entry,
        string $occurredOn,
        ?string $note = null,
        ?array $calculation = null,
        string $activityAction = 'money_movement_recorded',
        ?string $sourceReference = null,
        bool $allowOverpayment = false,
    ): self {
        return new self($amountMinor, $currency, $entry, $occurredOn, $note, $allowOverpayment, $calculation, $activityAction, $sourceReference);
    }

    public static function settlement(
        int $amountMinor,
        string $currency,
        string $occurredOn,
        ?string $note = null,
    ): self {
        return new self($amountMinor, $currency, null, $occurredOn, $note, false);
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class CreateRecordProposalData
{
    public const int MAX_EXPIRY_DAYS = 90;

    public const int DEFAULT_EXPIRY_DAYS = 14;

    /**
     * @param  array<string, mixed>  $terms
     */
    private function __construct(
        public ProposalKind $kind,
        public array $terms,
        public ?string $rationale,
        public CarbonInterface $expiresAt,
        public bool $send,
    ) {}

    public function withSend(bool $send): self
    {
        return new self($this->kind, $this->terms, $this->rationale, $this->expiresAt, $send);
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        $kind = ProposalKind::tryFrom(is_string($input['kind'] ?? null) ? $input['kind'] : '');
        if ($kind === null) {
            throw ValidationException::withMessages(['kind' => 'Choose a proposal type.']);
        }

        $rules = match ($kind) {
            ProposalKind::DueDateExtension => [
                'dueOn' => ['required', 'date'],
            ],
            ProposalKind::Pause => [
                'untilOn' => ['nullable', 'date'],
            ],
            ProposalKind::PartialForgiveness => [
                'amount' => ['required', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
                'currency' => ['required', 'string', 'size:3'],
            ],
            ProposalKind::RevisedInstalments => [
                'count' => ['required', 'integer', 'min:1', 'max:600'],
                'frequency' => ['required', 'string', 'in:weekly,monthly'],
                'firstDueOn' => ['nullable', 'date'],
                'payDayOfMonth' => ['nullable', 'integer', 'min:1', 'max:28'],
            ],
            ProposalKind::ReducedCharge => [
                'charge' => ['required', 'array'],
                'currency' => ['required', 'string', 'size:3'],
            ],
            ProposalKind::AlternateSettlement => [
                'otherObligationId' => ['required', 'uuid'],
                'amount' => ['required', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
                'currency' => ['required', 'string', 'size:3'],
            ],
            ProposalKind::TriPartySettlement => [
                'fromObligationId' => ['required', 'uuid'],
                'toObligationId' => ['required', 'uuid', 'different:fromObligationId'],
                'amount' => ['required', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
                'currency' => ['required', 'string', 'size:3'],
            ],
        };

        /** @var array<string, mixed> $validated */
        $validated = Validator::make($input, $rules + [
            'rationale' => ['nullable', 'string', 'max:2000'],
            'expiresInDays' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_EXPIRY_DAYS],
            'send' => ['nullable', 'boolean'],
        ])->validate();

        $terms = match ($kind) {
            ProposalKind::DueDateExtension => [
                'due_on' => Carbon::parse((string) $validated['dueOn'])->toDateString(),
            ],
            ProposalKind::Pause => [
                'until_on' => ($validated['untilOn'] ?? null) === null ? null : Carbon::parse((string) $validated['untilOn'])->toDateString(),
            ],
            ProposalKind::PartialForgiveness => self::forgivenessTerms($validated),
            ProposalKind::RevisedInstalments => self::instalmentTerms($validated),
            ProposalKind::ReducedCharge => self::reducedChargeTerms($validated),
            ProposalKind::AlternateSettlement => self::alternateSettlementTerms($validated),
            ProposalKind::TriPartySettlement => self::settlementTerms($validated),
        };

        $days = isset($validated['expiresInDays']) ? (int) $validated['expiresInDays'] : self::DEFAULT_EXPIRY_DAYS;

        return new self(
            $kind,
            $terms,
            StringNormalizer::optionalTrimmed($validated['rationale'] ?? null),
            now()->addDays($days),
            (bool) ($validated['send'] ?? false),
        );
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private static function forgivenessTerms(array $validated): array
    {
        $currency = StringNormalizer::uppercaseTrimmed((string) $validated['currency']);
        try {
            $money = Money::parseMajor((string) $validated['amount'], $currency);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['amount' => __($exception->getMessage())]);
        }
        if ($money->amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter a positive amount.']);
        }

        return ['amount_minor' => $money->amountMinor, 'currency' => $currency];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private static function reducedChargeTerms(array $validated): array
    {
        $currency = StringNormalizer::uppercaseTrimmed((string) $validated['currency']);
        /** @var array<string, mixed> $charge */
        $charge = is_array($validated['charge'] ?? null) ? $validated['charge'] : [];
        $charge['currency'] ??= $currency;
        $terms = SaveChargeTermsData::fromInput($charge);
        if ($terms->currency !== $currency) {
            throw ValidationException::withMessages(['currency' => 'Reduced charge terms must use the stated currency.']);
        }

        return [
            'currency' => $currency,
            'mode' => $terms->mode,
            'kind' => $terms->kind,
            'rate' => $terms->rate,
            'basis' => $terms->basis,
            'period' => $terms->period,
            'grace_days' => $terms->graceDays,
            'cap_minor' => $terms->capMinor,
            'total_payable_minor' => $terms->totalPayableMinor,
            'penalty_kind' => $terms->penaltyKind,
            'penalty_value' => $terms->penaltyValue,
            'allocation_order' => $terms->allocationOrder,
            'is_formal' => $terms->isFormal,
            'fixed_total_agreed_upfront' => $terms->fixedTotalAgreedUpfront,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private static function alternateSettlementTerms(array $validated): array
    {
        $currency = StringNormalizer::uppercaseTrimmed((string) $validated['currency']);
        try {
            $money = Money::parseMajor((string) $validated['amount'], $currency);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['amount' => __($exception->getMessage())]);
        }
        if ($money->amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter a positive amount.']);
        }

        return [
            'other_obligation_id' => strtolower((string) $validated['otherObligationId']),
            'amount_minor' => $money->amountMinor,
            'currency' => $currency,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private static function settlementTerms(array $validated): array
    {
        $currency = StringNormalizer::uppercaseTrimmed((string) $validated['currency']);
        try {
            $money = Money::parseMajor((string) $validated['amount'], $currency);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['amount' => __($exception->getMessage())]);
        }
        if ($money->amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter a positive amount.']);
        }

        return [
            'from_obligation_id' => strtolower((string) $validated['fromObligationId']),
            'to_obligation_id' => strtolower((string) $validated['toObligationId']),
            'amount_minor' => $money->amountMinor,
            'currency' => $currency,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private static function instalmentTerms(array $validated): array
    {
        $firstDueOn = $validated['firstDueOn'] ?? null;
        $payDay = $validated['payDayOfMonth'] ?? null;
        if (($firstDueOn === null) === ($payDay === null) || ($payDay !== null && $validated['frequency'] !== 'monthly')) {
            throw ValidationException::withMessages(['firstDueOn' => 'Choose a first due date or a monthly pay day from 1 to 28.']);
        }

        return [
            'count' => (int) $validated['count'],
            'frequency' => (string) $validated['frequency'],
            'first_due_on' => $firstDueOn === null ? null : Carbon::parse((string) $firstDueOn)->toDateString(),
            'pay_day' => $payDay === null ? null : (int) $payDay,
        ];
    }
}

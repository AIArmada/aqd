<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Data;

use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class OffsetObligationsData
{
    private function __construct(
        public string $payableObligationId,
        public string $receivableObligationId,
        public int $amountMinor,
        public string $currency,
        public string $occurredOn,
        public bool $agreementAttested = false,
        public ?string $agreementProposalId = null,
    ) {}

    public function withAgreementProposal(string $proposalId): self
    {
        return new self(
            payableObligationId: $this->payableObligationId,
            receivableObligationId: $this->receivableObligationId,
            amountMinor: $this->amountMinor,
            currency: $this->currency,
            occurredOn: $this->occurredOn,
            agreementAttested: $this->agreementAttested,
            agreementProposalId: $proposalId,
        );
    }

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'payableObligationId' => ['required', 'uuid'],
            'receivableObligationId' => ['required', 'uuid', 'different:payableObligationId'],
            'amount' => ['required', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'currency' => ['required', 'string', 'size:3'],
            'occurredOn' => ['required', 'date_format:Y-m-d'],
            'agreementAttested' => ['required', 'accepted'],
        ];
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        /** @var array{payableObligationId: string, receivableObligationId: string, amount: string, currency: string, occurredOn: string, agreementAttested: mixed} $validated */
        $validated = Validator::make($input, self::rules())->validate();
        $currency = StringNormalizer::uppercase($validated['currency']);

        try {
            $money = Money::parseMajor($validated['amount'], $currency);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['amount' => $exception->getMessage()]);
        }

        if ($money->amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter a positive amount.']);
        }

        return new self(
            $validated['payableObligationId'],
            $validated['receivableObligationId'],
            $money->amountMinor,
            $money->currency,
            $validated['occurredOn'],
            agreementAttested: filter_var($validated['agreementAttested'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }
}

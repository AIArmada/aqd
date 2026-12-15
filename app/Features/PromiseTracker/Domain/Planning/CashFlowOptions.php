<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Planning;

use InvalidArgumentException;

final readonly class CashFlowOptions
{
    public const int MAX_HORIZON_DAYS = 366;

    private function __construct(
        public int $startingCashMinor,
        public int $horizonDays,
        public bool $includeExpectedReceipts,
        public int $extraIncomeMinor,
        public int $incomeReductionBps,
        public ?string $asOfDate,
    ) {}

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input = []): self
    {
        $startingCash = (int) ($input['startingCashMinor'] ?? 0);
        $horizonDays = (int) ($input['horizonDays'] ?? 0);
        $extraIncome = (int) ($input['extraIncomeMinor'] ?? 0);
        $reductionBps = (int) ($input['incomeReductionBps'] ?? 0);
        $asOf = isset($input['asOfDate']) ? (string) $input['asOfDate'] : null;

        if ($startingCash < 0 || $extraIncome < 0) {
            throw new InvalidArgumentException('Cash inputs cannot be negative.');
        }

        if ($reductionBps < 0 || $reductionBps > 10000) {
            throw new InvalidArgumentException('Income reduction must be between 0 and 10000 basis points.');
        }

        if ($horizonDays < 0 || $horizonDays > self::MAX_HORIZON_DAYS) {
            throw new InvalidArgumentException('Horizon must be between 0 and '.self::MAX_HORIZON_DAYS.' days.');
        }

        if ($asOf !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) !== 1) {
            throw new InvalidArgumentException('Reference date must use Y-m-d format.');
        }

        return new self(
            $startingCash,
            $horizonDays,
            (bool) ($input['includeExpectedReceipts'] ?? false),
            $extraIncome,
            $reductionBps,
            $asOf,
        );
    }

    public static function defaults(): self
    {
        return self::fromInput([]);
    }

    /** @param array<string, mixed> $overrides */
    public function with(array $overrides): self
    {
        return self::fromInput(array_merge([
            'startingCashMinor' => $this->startingCashMinor,
            'horizonDays' => $this->horizonDays,
            'includeExpectedReceipts' => $this->includeExpectedReceipts,
            'extraIncomeMinor' => $this->extraIncomeMinor,
            'incomeReductionBps' => $this->incomeReductionBps,
            'asOfDate' => $this->asOfDate,
        ], $overrides));
    }
}

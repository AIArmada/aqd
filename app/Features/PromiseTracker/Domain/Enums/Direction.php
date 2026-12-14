<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Enums;

enum Direction: string
{
    case Payable = 'payable';
    case Receivable = 'receivable';

    public static function fromRequest(string|self $direction): self
    {
        return $direction instanceof self ? $direction : self::from($direction);
    }

    public function label(): string
    {
        return match ($this) {
            self::Payable => 'You owe them',
            self::Receivable => 'They owe you',
        };
    }

    public function descriptionFor(SubjectType $subjectType): string
    {
        return match ($subjectType) {
            SubjectType::Money => match ($this) {
                self::Payable => 'I need to pay them.',
                self::Receivable => 'I expect to receive payment.',
            },
            SubjectType::Quantity => match ($this) {
                self::Payable => 'I need to give them an item or time.',
                self::Receivable => 'I expect to receive an item or time.',
            },
            SubjectType::Commitment => match ($this) {
                self::Payable => 'I need to do something for them.',
                self::Receivable => 'I expect them to do something for me.',
            },
        };
    }

    public function opposite(): self
    {
        return match ($this) {
            self::Payable => self::Receivable,
            self::Receivable => self::Payable,
        };
    }

    public function forBalance(int $balance): self
    {
        return $balance < 0 ? $this->opposite() : $this;
    }

    /** @return 'to_pay'|'to_receive' */
    public function bucketForBalance(int $balance): string
    {
        return $this->forBalance($balance) === self::Payable ? 'to_pay' : 'to_receive';
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Money;

use OverflowException;

final class MoneyRangeException extends OverflowException {}

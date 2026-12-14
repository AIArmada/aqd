<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Quantities;

use App\Features\PromiseTracker\Models\QuantitySubject;
use Illuminate\Validation\ValidationException;

final class QuantityValidator
{
    public static function isZero(string $quantity): bool
    {
        return preg_match('/^0+(?:\.0{1,4})?$/', $quantity) === 1;
    }

    /** @return numeric-string */
    public static function positive(string $quantity, string $field, bool $fractionable = true): string
    {
        if (! is_numeric($quantity) || preg_match('/^\d+(?:\.\d{1,4})?$/D', $quantity) !== 1) {
            throw ValidationException::withMessages([$field => __('Enter a valid quantity.')]);
        }

        if (self::isZero($quantity)) {
            throw ValidationException::withMessages([$field => __('Enter a positive quantity.')]);
        }

        if (strlen(ltrim(explode('.', $quantity, 2)[0], '0')) > 14) {
            throw ValidationException::withMessages([$field => __('Quantity exceeds the supported range.')]);
        }

        if (! $fractionable && preg_match('/\.\d*[1-9]/', $quantity) === 1) {
            throw ValidationException::withMessages([$field => __('This promise only accepts whole quantities.')]);
        }

        return $quantity;
    }

    /**
     * @param  numeric-string  $remaining
     * @return numeric-string
     */
    public function assertCanReturn(QuantitySubject $subject, string $quantity, string $remaining): string
    {
        $quantity = self::positive($quantity, 'quantity', $subject->is_fractionable);

        if (bccomp($quantity, $remaining, 4) > 0) {
            throw ValidationException::withMessages(['quantity' => __('The return exceeds the outstanding quantity.')]);
        }

        return $quantity;
    }
}

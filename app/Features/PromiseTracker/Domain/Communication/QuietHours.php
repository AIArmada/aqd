<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Communication;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * A user-chosen daily quiet window in local profile time.
 *
 * Both bounds are zero-padded HH:MM strings, so lexicographic comparison is
 * chronological. A window whose end is not after its start wraps past
 * midnight (for example 22:00-07:00).
 */
final readonly class QuietHours
{
    public static function assertValid(?string $start, ?string $end): void
    {
        if (($start === null) !== ($end === null)) {
            throw ValidationException::withMessages([
                'quietHoursStart' => 'Set both quiet-hour bounds together, or clear both.',
            ]);
        }
        if ($start === null) {
            return;
        }
        foreach (['quietHoursStart' => $start, 'quietHoursEnd' => $end] as $key => $value) {
            if ($value === null || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $value) !== 1) {
                throw ValidationException::withMessages([$key => 'Use a 24-hour HH:MM time.']);
            }
        }
        if ($start === $end) {
            throw ValidationException::withMessages([
                'quietHoursEnd' => 'Quiet hours must cover at least part of a day.',
            ]);
        }
    }

    public static function contains(string $start, string $end, string $time): bool
    {
        if ($start < $end) {
            return $time >= $start && $time < $end;
        }

        return $time >= $start || $time < $end;
    }

    /**
     * The next occurrence of the window end strictly after $now.
     */
    public static function endsAt(string $start, string $end, CarbonImmutable $now): CarbonImmutable
    {
        $candidate = $now->setTime((int) substr($end, 0, 2), (int) substr($end, 3, 2));

        return $candidate->greaterThan($now) ? $candidate : $candidate->addDay();
    }
}

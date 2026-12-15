<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Money;

use InvalidArgumentException;

/**
 * Exact household split primitives.
 *
 * Every mode allocates whole minor units that sum exactly to the total: equal
 * splits distribute the indivisible remainder one minor unit at a time in
 * deterministic party order, fixed splits must sum exactly, and percentage
 * splits reuse largest-remainder allocation. One person's payment never
 * reduces another person's share; shares only change by explicit agreement.
 */
final readonly class HouseholdSplit
{
    public function __construct(private LargestRemainderAllocator $allocator) {}

    /**
     * @param  list<string>  $partyIds
     * @return array<string, int>
     */
    public function equal(int $totalMinor, array $partyIds): array
    {
        $partyIds = array_values(array_unique($partyIds));
        if ($partyIds === []) {
            throw new InvalidArgumentException('An equal split needs at least one participant.');
        }
        if ($totalMinor < 0) {
            throw new InvalidArgumentException('Split totals cannot be negative.');
        }

        sort($partyIds);
        $count = count($partyIds);
        $each = intdiv($totalMinor, $count);
        $remainder = $totalMinor % $count;

        $allocations = [];
        foreach ($partyIds as $index => $partyId) {
            $allocations[$partyId] = $each + ($index < $remainder ? 1 : 0);
        }

        return $allocations;
    }

    /**
     * @param  array<string, int>  $fixedMinorByParty
     * @return array<string, int>
     */
    public function fixed(int $totalMinor, array $fixedMinorByParty): array
    {
        if ($fixedMinorByParty === []) {
            throw new InvalidArgumentException('A fixed split needs at least one participant.');
        }

        foreach ($fixedMinorByParty as $amount) {
            if ($amount < 0) {
                throw new InvalidArgumentException('Fixed shares cannot be negative.');
            }
        }

        if (Money::sumMinor(array_values($fixedMinorByParty)) !== $totalMinor) {
            throw new InvalidArgumentException('Fixed shares must sum exactly to the total.');
        }

        ksort($fixedMinorByParty);

        return $fixedMinorByParty;
    }

    /**
     * @param  array<string, string>  $percentByParty  Decimal percentages with up to two decimals, e.g. "33.33".
     * @return array<string, int>
     */
    public function percentage(int $totalMinor, array $percentByParty): array
    {
        if ($percentByParty === []) {
            throw new InvalidArgumentException('A percentage split needs at least one participant.');
        }
        if ($totalMinor < 0) {
            throw new InvalidArgumentException('Split totals cannot be negative.');
        }

        $shares = [];
        foreach ($percentByParty as $partyId => $percent) {
            if (preg_match('/^\d+(?:\.\d{1,2})?$/', $percent) !== 1 || ! is_numeric($percent)) {
                throw new InvalidArgumentException('Percentages allow up to two decimal places.');
            }
            $bps = (int) bcmul($percent, '100', 0);
            if ($bps <= 0) {
                throw new InvalidArgumentException('Percentages must be positive.');
            }
            $shares[] = ['party_id' => (string) $partyId, 'share_bps' => $bps];
        }

        return $this->allocator->allocate($totalMinor, $shares);
    }

    /**
     * @param  list<array{party_id: string, share_bps: int}>  $shares
     * @return array<string, int>
     */
    public function custom(int $totalMinor, array $shares): array
    {
        return $this->allocator->allocate($totalMinor, $shares);
    }

    /**
     * Derive stored basis points from fixed amounts.
     *
     * Fixed shares are authoritative in minor units; the derived points only
     * feed percentage displays and fallbacks. They always sum to exactly
     * 10000 with at least one point per party, using exact decimal
     * arithmetic and deterministic party ordering.
     *
     * @param  array<string, int>  $fixedMinorByParty
     * @return array<string, int>
     */
    public function fixedToBps(array $fixedMinorByParty): array
    {
        if ($fixedMinorByParty === []) {
            throw new InvalidArgumentException('A fixed split needs at least one participant.');
        }
        if (count($fixedMinorByParty) > 10000) {
            throw new InvalidArgumentException('A fixed split cannot represent more than 10000 participants.');
        }

        foreach ($fixedMinorByParty as $amount) {
            if ($amount <= 0) {
                throw new InvalidArgumentException('Fixed shares must be positive.');
            }
        }

        $total = Money::sumMinor(array_values($fixedMinorByParty));
        if ($total <= 0) {
            throw new InvalidArgumentException('Fixed shares must total a positive amount.');
        }

        $partyIds = array_keys($fixedMinorByParty);
        sort($partyIds);
        $pool = 10000 - count($partyIds);
        $totalString = (string) $total;
        $poolString = (string) $pool;

        $bps = [];
        $remainders = [];
        $allocated = 0;
        foreach ($partyIds as $partyId) {
            $numerator = bcmul((string) $fixedMinorByParty[$partyId], $poolString);
            $extra = (int) bcdiv($numerator, $totalString, 0);
            $bps[$partyId] = 1 + $extra;
            $remainders[] = ['party_id' => $partyId, 'remainder' => bcmod($numerator, $totalString)];
            $allocated += $extra;
        }

        usort($remainders, static fn (array $left, array $right): int => bccomp($right['remainder'], $left['remainder']) ?: strcmp($left['party_id'], $right['party_id']));
        for ($index = 0; $index < $pool - $allocated; $index++) {
            $bps[$remainders[$index]['party_id']]++;
        }

        return $bps;
    }

    /**
     * Canonical percentage-to-basis-points conversion for share inputs.
     */
    public function percentToBps(string $percent): int
    {
        if (preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/D', $percent, $matches) !== 1) {
            throw new InvalidArgumentException('Percentages allow up to two decimal places.');
        }

        $bps = ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '0', 2, '0');
        if ($bps < 1 || $bps > 10000) {
            throw new InvalidArgumentException('Percentages must be between 0.01 and 100.00.');
        }

        return $bps;
    }

    public function bpsToPercent(int $bps): string
    {
        if ($bps < 1 || $bps > 10000) {
            throw new InvalidArgumentException('Basis points must be between 1 and 10000.');
        }

        $percent = intdiv($bps, 100).'.'.str_pad((string) ($bps % 100), 2, '0', STR_PAD_LEFT);

        return rtrim(rtrim($percent, '0'), '.');
    }

    /**
     * Exact stored shares for an equal split, when evenly representable.
     *
     * @param  list<string>  $partyIds
     * @return list<array{partyId: string, shareBps: int}>
     */
    public function equalShareBps(array $partyIds): array
    {
        $partyIds = array_values(array_unique($partyIds));
        if ($partyIds === [] || 10000 % count($partyIds) !== 0) {
            throw new InvalidArgumentException('Equal shares need a participant count that divides 10000 basis points exactly.');
        }

        sort($partyIds);
        $bps = intdiv(10000, count($partyIds));

        return array_map(static fn (string $partyId): array => ['partyId' => $partyId, 'shareBps' => $bps], $partyIds);
    }

    /**
     * @param  array<string, string>  $percentByParty
     * @return list<array{partyId: string, shareBps: int}>
     */
    public function percentageShareBps(array $percentByParty): array
    {
        if ($percentByParty === []) {
            throw new InvalidArgumentException('A percentage split needs at least one participant.');
        }

        $shares = [];
        foreach ($percentByParty as $partyId => $percent) {
            $percent = (string) $percent;
            if (preg_match('/^\d+(?:\.\d{1,2})?$/', $percent) !== 1 || ! is_numeric($percent)) {
                throw new InvalidArgumentException('Percentages allow up to two decimal places.');
            }
            $bps = (int) bcmul($percent, '100', 0);
            if ($bps <= 0 || $bps > 10000) {
                throw new InvalidArgumentException('Percentages must be positive.');
            }
            $shares[] = ['partyId' => (string) $partyId, 'shareBps' => $bps];
        }

        if (array_sum(array_column($shares, 'shareBps')) !== 10000) {
            throw new InvalidArgumentException('Percentages must total exactly 100.');
        }

        usort($shares, static fn (array $left, array $right): int => $left['partyId'] <=> $right['partyId']);

        return $shares;
    }
}

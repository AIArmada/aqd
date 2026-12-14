<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\User;

class NettingSuggestion
{
    public function __construct(private readonly PartyExposure $partyExposure) {}

    /**
     * @return array<string, list<array{from_party: Party, to_party: Party, amount_minor: int, currency: string}>>
     */
    public function forProfile(FinancialProfile $profile, User $viewer): array
    {
        $netByCurrency = [];
        $parties = $profile->parties()->visibleTo($viewer)->orderBy('id')->get();
        $exposures = $this->partyExposure->forParties($parties, $viewer);
        foreach ($parties as $party) {
            $exposure = $exposures[(string) $party->getKey()];
            $currencies = array_unique(array_merge(array_keys($exposure['to_pay']), array_keys($exposure['to_receive'])));
            foreach ($currencies as $currency) {
                $net = ($exposure['to_receive'][$currency] ?? 0) - ($exposure['to_pay'][$currency] ?? 0);
                if ($net !== 0) {
                    $netByCurrency[$currency][(string) $party->getKey()] = ['party' => $party, 'net' => $net];
                }
            }
        }

        $suggestions = [];
        foreach ($netByCurrency as $currency => $partyNets) {
            $payables = array_values(array_filter($partyNets, static fn (array $entry): bool => $entry['net'] < 0));
            $creditors = array_values(array_filter($partyNets, static fn (array $entry): bool => $entry['net'] > 0));
            usort($payables, static fn (array $left, array $right): int => (abs($right['net']) <=> abs($left['net'])) ?: strcmp((string) $left['party']->getKey(), (string) $right['party']->getKey())
            );
            usort($creditors, static fn (array $left, array $right): int => ($right['net'] <=> $left['net']) ?: strcmp((string) $left['party']->getKey(), (string) $right['party']->getKey())
            );

            $currencySuggestions = [];
            $payableIndex = 0;
            $creditorIndex = 0;
            while (isset($payables[$payableIndex], $creditors[$creditorIndex])) {
                $amount = min(abs($payables[$payableIndex]['net']), $creditors[$creditorIndex]['net']);
                $currencySuggestions[] = [
                    'from_party' => $creditors[$creditorIndex]['party'],
                    'to_party' => $payables[$payableIndex]['party'],
                    'amount_minor' => $amount,
                    'currency' => $currency,
                ];
                $payables[$payableIndex]['net'] += $amount;
                $creditors[$creditorIndex]['net'] -= $amount;
                if ($payables[$payableIndex]['net'] === 0) {
                    $payableIndex++;
                }
                if ($creditors[$creditorIndex]['net'] === 0) {
                    $creditorIndex++;
                }
            }
            $suggestions[$currency] = $currencySuggestions;
        }

        ksort($suggestions);

        return $suggestions;
    }
}

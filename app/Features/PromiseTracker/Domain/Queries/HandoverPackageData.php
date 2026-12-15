<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\TrustedContact;

final readonly class HandoverPackageData
{
    public function __construct(private MoneyBalanceQuery $moneyBalanceQuery) {}

    /** @return array<string, mixed> */
    public function forProfile(FinancialProfile $profile): array
    {
        $records = Record::query()
            ->where('profile_id', $profile->getKey())
            ->where('is_handover_shared', true)
            ->with(['partyLinks.party', 'obligations.moneySubject', 'obligations.moneyMovements'])
            ->orderBy('title')
            ->get();

        $obligationIds = $records->flatMap(fn (Record $record): array => $record->obligations->modelKeys())->values()->all();
        $balances = $this->moneyBalanceQuery->forObligations(array_values(array_map(static fn (mixed $id): string => (string) $id, $obligationIds)));

        return [
            'format' => 'ipromise-handover-payload',
            'version' => 1,
            'generated_at' => now()->toIso8601String(),
            'profile' => [
                'name' => $profile->name,
                'base_currency' => $profile->base_currency,
                'timezone' => $profile->timezone,
            ],
            'trusted_contacts' => TrustedContact::query()
                ->where('financial_profile_id', $profile->getKey())
                ->orderBy('name')
                ->get()
                ->map(static fn (TrustedContact $contact): array => [
                    'name' => $contact->name,
                    'status' => $contact->status->value,
                    'review_due_at' => $contact->review_due_at?->toIso8601String(),
                ])->values()->all(),
            'records' => $records->map(fn (Record $record): array => [
                'title' => $record->title,
                'is_archived' => $record->is_archived,
                'parties' => $record->partyLinks->map(static fn ($link): array => [
                    'name' => $link->party?->display_name,
                    'role' => $link->role->value,
                ])->values()->all(),
                'obligations' => $record->obligations->map(fn (Obligation $obligation): array => [
                    'title' => $obligation->title,
                    'direction' => $obligation->direction->value,
                    'status' => $obligation->status->value,
                    'due_on' => $obligation->due_on?->toDateString(),
                    'currency' => $obligation->moneySubject?->currency,
                    'balances' => $balances[(string) $obligation->getKey()] ?? [],
                    'movements' => $obligation->moneyMovements
                        ->filter(static fn (MoneyMovement $movement): bool => $movement->status === MovementStatus::Confirmed)
                        ->map(static fn (MoneyMovement $movement): array => [
                            'entry' => $movement->entry->value,
                            'amount_minor' => $movement->amount_minor,
                            'currency' => $movement->currency,
                            'occurred_on' => $movement->occurred_on->toDateString(),
                            'verification_level' => $movement->verification_level->value,
                        ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }
}

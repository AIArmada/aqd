<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\TrustedContact;
use Illuminate\Validation\ValidationException;

final readonly class HandoverPackageData
{
    public const int MAX_PAYLOAD_BYTES = 16_777_216;

    public function __construct(private MoneyBalanceQuery $moneyBalanceQuery) {}

    /** @return array<string, mixed> */
    public function forProfile(FinancialProfile $profile): array
    {
        $bytes = 512;
        $trustedContacts = [];
        foreach (TrustedContact::query()
            ->where('financial_profile_id', $profile->getKey())
            ->orderBy('name')
            ->lazyById(200) as $contact) {
            $row = [
                'name' => $contact->name,
                'status' => $contact->status->value,
                'review_due_at' => $contact->review_due_at?->toIso8601String(),
            ];
            $bytes += strlen((string) json_encode($row, JSON_THROW_ON_ERROR)) + 1;
            $this->assertWithinBounds($bytes);
            $trustedContacts[] = $row;
        }

        $records = [];
        $recordQuery = Record::query()
            ->where('profile_id', $profile->getKey())
            ->where('is_handover_shared', true)
            ->with(['partyLinks.party'])
            ->orderBy('records.id');

        foreach ($recordQuery->lazyById(100) as $record) {
            $recordPayload = $this->recordPayload($record, $bytes);
            $bytes += strlen((string) json_encode($recordPayload, JSON_THROW_ON_ERROR)) + 1;
            $this->assertWithinBounds($bytes);
            $records[] = $recordPayload;
        }

        return [
            'format' => 'ipromise-handover-payload',
            'version' => 1,
            'generated_at' => now()->toIso8601String(),
            'profile' => [
                'name' => $profile->name,
                'base_currency' => $profile->base_currency,
                'timezone' => $profile->timezone,
            ],
            'trusted_contacts' => $trustedContacts,
            'records' => $records,
        ];
    }

    private function assertWithinBounds(int $bytes): void
    {
        if ($bytes > self::MAX_PAYLOAD_BYTES) {
            throw ValidationException::withMessages(['handover' => __('promises.handover_too_large')]);
        }
    }

    /** @return array<string, mixed> */
    private function recordPayload(Record $record, int $bytesSoFar): array
    {
        $obligations = [];
        $obligationIds = [];

        foreach ($record->obligations()->with('moneySubject')->lazy(200) as $obligation) {
            $obligationIds[] = (string) $obligation->getKey();
        }
        $balances = $obligationIds === [] ? [] : $this->moneyBalanceQuery->forObligations($obligationIds);

        $bytes = $bytesSoFar;
        foreach ($record->obligations()->with('moneySubject')->lazy(200) as $obligation) {
            $movements = [];
            foreach ($obligation->moneyMovements()
                ->where('status', MovementStatus::Confirmed->value)
                ->lazy(200) as $movement) {
                $row = [
                    'entry' => $movement->entry->value,
                    'amount_minor' => $movement->amount_minor,
                    'currency' => $movement->currency,
                    'occurred_on' => $movement->occurred_on->toDateString(),
                    'verification_level' => $movement->verification_level->value,
                ];
                $bytes += strlen((string) json_encode($row, JSON_THROW_ON_ERROR)) + 1;
                $this->assertWithinBounds($bytes);
                $movements[] = $row;
            }

            $obligations[] = [
                'title' => $obligation->title,
                'direction' => $obligation->direction->value,
                'status' => $obligation->status->value,
                'due_on' => $obligation->due_on?->toDateString(),
                'currency' => $obligation->moneySubject?->currency,
                'balances' => $balances[(string) $obligation->getKey()] ?? [],
                'movements' => $movements,
            ];
        }

        return [
            'title' => $record->title,
            'is_archived' => $record->is_archived,
            'parties' => $record->partyLinks->map(static fn ($link): array => [
                'name' => $link->party?->display_name,
                'role' => $link->role->value,
            ])->values()->all(),
            'obligations' => $obligations,
        ];
    }
}

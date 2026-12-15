<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Instalment;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\Reminder;
use App\Features\PromiseTracker\Models\TrustedContact;
use Illuminate\Database\Eloquent\Builder;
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
            ->where('status', '!=', TrustedContactStatus::Revoked->value)
            ->orderBy('name')
            ->orderBy('id')
            ->lazy(200) as $contact) {
            $row = [
                'name' => $contact->name,
                'email' => $contact->reviewIsCurrent() ? $contact->email : null,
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
            'disclosure_note' => 'Read-only handover snapshot of the marked records listed. This package does not transfer account ownership, workspace authority, or legal executor authority.',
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

    private function countRow(int &$bytes, mixed $row): void
    {
        $bytes += strlen((string) json_encode($row, JSON_THROW_ON_ERROR)) + 1;
        $this->assertWithinBounds($bytes);
    }

    /** @return array<string, mixed> */
    private function recordPayload(Record $record, int $bytesSoFar): array
    {
        $bytes = $bytesSoFar;
        $obligationIds = [];
        foreach ($record->obligations()->lazy(200) as $obligation) {
            $obligationIds[] = (string) $obligation->getKey();
        }
        $balances = $obligationIds === [] ? [] : $this->moneyBalanceQuery->forObligations($obligationIds);

        $obligations = [];
        $obligationIndexes = [];
        $movementIds = [];
        $returnIds = [];
        $movementObligation = [];
        $returnObligation = [];
        foreach ($record->obligations()->with(['moneySubject', 'quantitySubject', 'commitmentSubject'])->lazy(200) as $obligation) {
            $movements = [];
            foreach ($obligation->moneyMovements()->lazy(200) as $movement) {
                $movementIds[] = (string) $movement->getKey();
                $movementObligation[(string) $movement->getKey()] = (string) $obligation->getKey();
                $row = [
                    'entry' => $movement->entry->value,
                    'amount_minor' => $movement->amount_minor,
                    'currency' => $movement->currency,
                    'occurred_on' => $movement->occurred_on->toDateString(),
                    'verification_level' => $movement->verification_level->value,
                    'status' => $movement->status->value,
                ];
                $this->countRow($bytes, $row);
                $movements[] = $row;
            }

            $returns = [];
            foreach ($obligation->quantityReturns()->lazy(200) as $return) {
                $returnIds[] = (string) $return->getKey();
                $returnObligation[(string) $return->getKey()] = (string) $obligation->getKey();
                $row = [
                    'quantity' => (string) $return->quantity,
                    'occurred_on' => $return->occurred_on->toDateString(),
                    'status' => $return->status->value,
                    'void_reason' => $return->void_reason,
                ];
                $this->countRow($bytes, $row);
                $returns[] = $row;
            }

            $instalments = [];
            foreach (Instalment::query()->where('obligation_id', $obligation->getKey())->orderBy('sequence')->lazy(200) as $instalment) {
                $row = [
                    'sequence' => $instalment->sequence,
                    'due_on' => $instalment->due_on->toDateString(),
                    'amount_minor' => $instalment->amount_minor,
                    'currency' => $instalment->currency,
                    'paid_minor' => $instalment->paid_minor,
                ];
                $this->countRow($bytes, $row);
                $instalments[] = $row;
            }

            $reminders = [];
            foreach (Reminder::query()->where('obligation_id', $obligation->getKey())->orderBy('remind_on')->orderBy('id')->lazy(200) as $reminder) {
                $row = [
                    'remind_on' => $reminder->remind_on->toDateString(),
                    'snoozed_until' => $reminder->snoozed_until?->toDateString(),
                    'channel' => $reminder->channel->value,
                    'status' => $reminder->status->value,
                ];
                $this->countRow($bytes, $row);
                $reminders[] = $row;
            }

            $obligationIndexes[(string) $obligation->getKey()] = count($obligations);
            $obligations[] = [
                'title' => $obligation->title,
                'direction' => $obligation->direction->value,
                'status' => $obligation->status->value,
                'subject_type' => $obligation->subject_type->value,
                'due_on' => $obligation->due_on?->toDateString(),
                'currency' => $obligation->moneySubject?->currency,
                'balances' => $balances[(string) $obligation->getKey()] ?? [],
                'quantity_subject' => $obligation->quantitySubject === null ? null : [
                    'name' => $obligation->quantitySubject->name,
                    'total' => (string) $obligation->quantitySubject->total,
                    'unit' => $obligation->quantitySubject->unit,
                    'is_fractionable' => $obligation->quantitySubject->is_fractionable,
                ],
                'commitment_subject' => $obligation->commitmentSubject === null ? null : [
                    'done_criteria' => $obligation->commitmentSubject->done_criteria,
                    'completed_at' => $obligation->commitmentSubject->completed_at?->toIso8601String(),
                    'completion_note' => $obligation->commitmentSubject->completion_note,
                ],
                'movements' => $movements,
                'returns' => $returns,
                'instalments' => $instalments,
                'reminders' => $reminders,
                'evidence' => [],
            ];
        }

        $recordEvidence = [];
        $this->appendEvidence($record, $obligationIds, $movementIds, $returnIds, $obligationIndexes, $movementObligation, $returnObligation, $obligations, $recordEvidence, $bytes);

        return [
            'title' => $record->title,
            'is_archived' => $record->is_archived,
            'parties' => $record->partyLinks->map(static fn ($link): array => [
                'name' => $link->party?->display_name,
                'role' => $link->role->value,
            ])->values()->all(),
            'evidence' => $recordEvidence,
            'obligations' => $obligations,
        ];
    }

    /**
     * @param  list<string>  $obligationIds
     * @param  list<string>  $movementIds
     * @param  list<string>  $returnIds
     * @param  array<string, int>  $obligationIndexes
     * @param  array<string, string>  $movementObligation
     * @param  array<string, string>  $returnObligation
     * @param  array<int, array<string, mixed>>  $obligations
     * @param  list<array<string, mixed>>  $recordEvidence
     */
    private function appendEvidence(Record $record, array $obligationIds, array $movementIds, array $returnIds, array $obligationIndexes, array $movementObligation, array $returnObligation, array &$obligations, array &$recordEvidence, int &$bytes): void
    {

        $evidence = Attachment::query()
            ->where('profile_id', $record->profile_id)
            ->where('is_shared', true)
            ->whereIn('quarantine_status', [QuarantineStatus::SignatureChecked->value, QuarantineStatus::ScanClean->value])
            ->where(function (Builder $query) use ($record, $obligationIds, $movementIds, $returnIds): void {
                $query->where(function (Builder $parent) use ($record): void {
                    $parent->where('attachable_type', (new Record)->getMorphClass())
                        ->where('attachable_id', $record->getKey());
                });
                if ($obligationIds !== []) {
                    $query->orWhere(function (Builder $parent) use ($obligationIds): void {
                        $parent->where('attachable_type', (new Obligation)->getMorphClass())
                            ->whereIn('attachable_id', $obligationIds);
                    });
                }
                if ($movementIds !== []) {
                    $query->orWhere(function (Builder $parent) use ($movementIds): void {
                        $parent->where('attachable_type', (new MoneyMovement)->getMorphClass())
                            ->whereIn('attachable_id', $movementIds);
                    });
                }
                if ($returnIds !== []) {
                    $query->orWhere(function (Builder $parent) use ($returnIds): void {
                        $parent->where('attachable_type', (new QuantityReturn)->getMorphClass())
                            ->whereIn('attachable_id', $returnIds);
                    });
                }
            })
            ->orderBy('attachments.created_at')
            ->orderBy('attachments.id')
            ->lazy(200);

        foreach ($evidence as $file) {
            if (! $file->quarantine_status->isDownloadableFor($file->mime, $file->link_url !== null)) {
                continue;
            }
            $parentKind = match ($file->attachable_type) {
                (new Record)->getMorphClass() => 'record',
                (new MoneyMovement)->getMorphClass() => 'movement',
                (new QuantityReturn)->getMorphClass() => 'return',
                default => 'obligation',
            };
            $row = [
                'parent' => $parentKind,
                'category' => $file->category->value,
                'provenance' => $file->provenance->value,
                'created_at' => $file->created_at->toIso8601String(),
            ];
            $this->countRow($bytes, $row);

            if ($parentKind === 'record') {
                $recordEvidence[] = $row;

                continue;
            }

            $ownerObligationId = null;
            if ($parentKind === 'obligation') {
                $ownerObligationId = (string) $file->attachable_id;
            } elseif ($parentKind === 'movement') {
                $ownerObligationId = $movementObligation[(string) $file->attachable_id] ?? null;
            } elseif ($parentKind === 'return') {
                $ownerObligationId = $returnObligation[(string) $file->attachable_id] ?? null;
            }
            $ownerIndex = $ownerObligationId === null ? null : ($obligationIndexes[$ownerObligationId] ?? null);
            if ($ownerIndex !== null) {
                $obligations[$ownerIndex]['evidence'][] = $row;
            }
        }
    }
}

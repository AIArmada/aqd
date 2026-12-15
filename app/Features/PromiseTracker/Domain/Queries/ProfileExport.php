<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Actions\Exports\ReadSnapshot;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Models\ActivityEntry;
use App\Features\PromiseTracker\Models\ApiToken;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\CommitmentSubject;
use App\Features\PromiseTracker\Models\ExchangeRate;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Instalment;
use App\Features\PromiseTracker\Models\InstalmentAllocation;
use App\Features\PromiseTracker\Models\LegacyAccessRequest;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\ObligationShare;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\PartyRelationship;
use App\Features\PromiseTracker\Models\PaymentDestination;
use App\Features\PromiseTracker\Models\ProfileEntitlement;
use App\Features\PromiseTracker\Models\ProfileInvite;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\ProposalConsent;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordParty;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\Reminder;
use App\Features\PromiseTracker\Models\RepaymentPlan;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\URL;
use OverflowException;
use RuntimeException;

final readonly class ProfileExport
{
    public const int ROW_CAP = 2000;

    public const int MAX_EXPORT_BYTES = ProfileArchiveLimits::MAX_EXPANDED_BYTES;

    public const int MAX_SYNC_BYTES = ProfileArchiveLimits::MAX_MANIFEST_BYTES;

    public function __construct(
        private readonly ProfileTotals $profileTotals,
        private readonly RecordVisibilityQuery $recordVisibilityQuery,
        private readonly AttachmentVisibilityQuery $attachmentVisibilityQuery,
        private bool $departedCreator = false,
    ) {}

    public function forDepartedCreator(): self
    {
        return new self($this->profileTotals, $this->recordVisibilityQuery, $this->attachmentVisibilityQuery, true);
    }

    /**
     * @param  list<string>  $recordIds
     * @return list<string>
     */
    public function activityIds(FinancialProfile $profile, User $viewer, array $recordIds): array
    {
        return array_values($this->activityQuery($profile, $viewer, $recordIds)->pluck('activity_entries.id')->map(static fn (mixed $id): string => (string) $id)->all());
    }

    public function rowCount(FinancialProfile $profile, User $viewer): int
    {
        $recordIds = $this->visibleRecordIds($profile, $viewer);
        $obligationIds = Obligation::query()->whereIn('record_id', clone $recordIds)->select('id');

        return (clone $recordIds)->count()
            + (clone $obligationIds)->count()
            + MoneyMovement::query()->whereIn('obligation_id', clone $obligationIds)->whereIn('status', [MovementStatus::Confirmed->value, MovementStatus::Voided->value])->count()
            + QuantityReturn::query()->whereIn('obligation_id', clone $obligationIds)->whereIn('status', [MovementStatus::Confirmed->value, MovementStatus::Voided->value])->count()
            + ObligationShare::query()->whereIn('obligation_id', clone $obligationIds)->count()
            + Instalment::query()->whereIn('obligation_id', clone $obligationIds)->count()
            + InstalmentAllocation::query()->whereIn('instalment_id', Instalment::query()->whereIn('obligation_id', clone $obligationIds)->select('id'))->count()
            + RecordShare::query()->whereIn('record_id', clone $recordIds)->count()
            + $this->attachmentQuery($profile, $viewer)->count()
            + $this->activityQuery($profile, $viewer)->count();
    }

    /** @return array<string, mixed> */
    public function payload(FinancialProfile $profile, User $viewer): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode($this->toJson($profile, $viewer), true, flags: JSON_THROW_ON_ERROR);

        return $payload;
    }

    public function toJson(FinancialProfile $profile, User $viewer): string
    {
        return $this->file($profile, $viewer, 'json')['contents'];
    }

    /**
     * @param  list<string>  $recordIds
     * @return iterable<int, Attachment>
     */
    public function attachmentFiles(FinancialProfile $profile, User $viewer, array $recordIds): iterable
    {
        return $this->attachmentQuery($profile, $viewer, $recordIds)
            ->where('attachments.quarantine_status', '!=', 'scan_rejected')
            ->oldest('created_at')
            ->oldest('id')
            ->lazy(200);
    }

    public function toCsv(FinancialProfile $profile, User $viewer): string
    {
        return $this->file($profile, $viewer, 'csv')['contents'];
    }

    /** @return array{contents: string, record_ids: list<string>} */
    public function file(FinancialProfile $profile, User $viewer, string $format): array
    {
        $handle = $this->temporaryStream();

        try {
            $manifest = $this->write($profile, $viewer, $format, $handle, false, self::MAX_SYNC_BYTES);
            rewind($handle);
            $contents = stream_get_contents($handle);
            if ($contents === false) {
                throw new RuntimeException('The export stream could not be read.');
            }

            return ['contents' => $contents, 'record_ids' => $manifest->recordIds];
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     */
    public function write(FinancialProfile $profile, User $viewer, string $format, $handle, bool $archive = false, ?int $maxBytes = null): ProfileExportManifest
    {
        $limit = $maxBytes ?? ($archive ? ProfileArchiveLimits::MAX_MANIFEST_BYTES : self::MAX_EXPORT_BYTES);
        $manifest = app(ReadSnapshot::class)->run(function () use ($profile, $viewer, $format, $handle, $archive, $limit): ProfileExportManifest {
            $current = FinancialProfile::query()->whereKey($profile->getKey())->firstOrFail();

            return match ($format) {
                'csv' => $this->writeCsv($current, $viewer, $handle, $limit),
                'json' => $this->writeJson($current, $viewer, $handle, $archive, $limit),
                default => throw new RuntimeException('Unsupported export format.'),
            };
        });
        if (! $this->manifestVisible($profile, $viewer, $manifest)) {
            throw new RuntimeException('The visible export scope changed while generating the export.');
        }

        return $manifest;
    }

    public function manifestVisible(FinancialProfile $profile, User $viewer, ProfileExportManifest $manifest): bool
    {
        if ($manifest->profileId !== $profile->getKey() || $manifest->userId !== $viewer->getKey()) {
            return false;
        }

        return app(ReadSnapshot::class)->run(fn (): bool => $this->scopeVisible($profile, $viewer, $manifest));
    }

    private function scopeVisible(FinancialProfile $profile, User $viewer, ProfileExportManifest $manifest): bool
    {
        $accessible = $this->departedCreator
            ? (new DepartedWorkspaceQuery)->forUser($viewer)->where('profile_id', $profile->getKey())->exists()
            : app(ProfileAccess::class)->accessibleProfiles($viewer)->whereKey($profile->getKey())->exists();
        if (! $accessible || $this->visibleRecordIds($profile, $viewer, $manifest->recordIds)->count() !== count($manifest->recordIds)) {
            return false;
        }

        $parties = $this->departedCreator
            ? $this->privateParties($profile, $viewer)
            : Party::query()->where('profile_id', $profile->getKey())->visibleTo($viewer);
        foreach (array_chunk($manifest->partyIds, 1000) as $ids) {
            if ((clone $parties)->whereKey($ids)->count() !== count($ids)) {
                return false;
            }
        }
        foreach (array_chunk($manifest->attachmentIds, 1000) as $ids) {
            if ($this->attachmentQuery($profile, $viewer, $manifest->recordIds)->whereKey($ids)->count() !== count($ids)) {
                return false;
            }
        }

        return array_all(array_chunk($manifest->activityIds, 1000), fn (array $ids): bool => $this->activityQuery($profile, $viewer, $manifest->recordIds)->whereKey($ids)->count() === count($ids));
    }

    /**
     * @param  resource  $handle
     */
    private function writeCsv(FinancialProfile $profile, User $viewer, $handle, int $maxBytes): ProfileExportManifest
    {
        $recordIds = [];
        $ids = $this->visibleRecords($profile, $viewer)->oldest('created_at')->oldest('id')->pluck('records.id');
        $snapshotIds = array_values($ids->all());

        CsvRowWriter::write($handle, ['type', 'id', 'record_id', 'obligation_id', 'title', 'direction', 'status', 'currency', 'amount_minor', 'occurred_on', 'quantity', 'attachment_url', 'actor', 'before', 'after'], $maxBytes);
        $totals = $this->totals($profile, $viewer, $snapshotIds);
        foreach (['to_pay', 'to_receive'] as $bucket) {
            foreach ($totals[$bucket] as $currency => $amount) {
                CsvRowWriter::write($handle, ['total', $bucket, '', '', '', '', '', $currency, $amount, '', '', ''], $maxBytes);
            }
        }

        foreach ($ids->chunk(200) as $batch) {
            $records = $this->visibleRecords($profile, $viewer)
                ->whereKey($batch->all())
                ->with([
                    'obligations.moneySubject',
                    'obligations.quantitySubject',
                    'obligations.moneyMovements' => function (Relation $query): void {
                        $query->whereIn('status', [MovementStatus::Confirmed->value, MovementStatus::Voided->value]);
                    },
                    'obligations.quantityReturns' => function (Relation $query): void {
                        $query->whereIn('status', [MovementStatus::Confirmed->value, MovementStatus::Voided->value]);
                    },
                ])
                ->oldest('created_at')
                ->oldest('id')
                ->get();

            foreach ($records as $record) {
                $recordIds[] = (string) $record->getKey();
                CsvRowWriter::write($handle, ['record', $record->getKey(), '', '', $record->title, '', $record->is_archived ? 'archived' : 'active', '', '', '', '', ''], $maxBytes);
                foreach ($record->obligations as $obligation) {
                    CsvRowWriter::write($handle, ['obligation', $obligation->getKey(), $record->getKey(), '', $obligation->title, $obligation->direction->value, $obligation->status->value, $obligation->moneySubject->currency ?? '', '', $obligation->due_on?->toDateString() ?? '', $obligation->quantitySubject->total ?? '', ''], $maxBytes);
                    foreach ($obligation->moneyMovements as $movement) {
                        CsvRowWriter::write($handle, ['movement', $movement->getKey(), $record->getKey(), $obligation->getKey(), '', $obligation->direction->value, $movement->status->value, $movement->currency, $movement->amount_minor, $movement->occurred_on->toDateString(), '', ''], $maxBytes);
                    }
                    foreach ($obligation->quantityReturns as $return) {
                        CsvRowWriter::write($handle, ['return', $return->getKey(), $record->getKey(), $obligation->getKey(), '', $obligation->direction->value, $return->status->value, '', '', $return->occurred_on->toDateString(), $return->quantity, ''], $maxBytes);
                    }
                }
            }
        }

        if (count($recordIds) !== count($snapshotIds)) {
            throw new RuntimeException('The visible records changed while generating the export.');
        }

        $attachmentIds = [];
        foreach ($this->attachmentManifest($profile, $viewer, $recordIds) as $attachment) {
            $attachmentIds[] = (string) $attachment['id'];
            CsvRowWriter::write($handle, ['attachment', $attachment['id'], '', '', $attachment['original_name'], '', '', '', '', $attachment['created_at'], '', $attachment['url']], $maxBytes);
        }
        $activityIds = [];
        foreach ($this->activities($profile, $viewer, $recordIds) as $activity) {
            $activityIds[] = (string) $activity['id'];
            CsvRowWriter::write($handle, [
                'activity',
                $activity['id'],
                '',
                '',
                $activity['action'],
                '',
                '',
                '',
                '',
                $activity['occurred_at'],
                '',
                '',
                $activity['actor'],
                json_encode($activity['before'], JSON_THROW_ON_ERROR),
                json_encode($activity['after'], JSON_THROW_ON_ERROR),
            ], $maxBytes);
        }

        return new ProfileExportManifest((string) $profile->getKey(), (string) $viewer->getKey(), $recordIds, $attachmentIds, $activityIds, []);
    }

    /** @param resource $handle */
    private function writeJson(FinancialProfile $profile, User $viewer, $handle, bool $archive, int $maxBytes): ProfileExportManifest
    {
        $records = $this->temporaryStream();
        $recordIds = [];
        $parties = [];
        $restorable = true;

        try {
            foreach ($this->recordBatches($profile, $viewer) as $batch) {
                $this->collectParties($batch, $parties);
                foreach ($batch as $record) {
                    if ($recordIds !== []) {
                        $this->writeBytes($records, ",\n", $maxBytes);
                    }
                    $this->writeBytes($records, json_encode($this->record($record), JSON_THROW_ON_ERROR), $maxBytes);
                    $restorable = $restorable && $this->hasCompleteOffsetPairs($record);
                    $recordIds[] = (string) $record->getKey();
                }
            }
            ksort($parties);

            $headerData = $this->header($profile, $viewer, $recordIds, $restorable);
            $partyIds = array_keys($parties);
            $directory = $headerData['private_directory'] ?? null;
            if (is_array($directory) && is_array($directory['parties'] ?? null)) {
                foreach ($directory['parties'] as $party) {
                    if (is_array($party) && is_string($party['id'] ?? null)) {
                        $partyIds[] = $party['id'];
                    }
                }
            }
            $header = json_encode([...$headerData, 'parties' => array_values($parties)], JSON_THROW_ON_ERROR);
            $this->writeBytes($handle, substr($header, 0, -1).",\n\"records\":[\n", $maxBytes);
            if ($this->streamPosition($handle) + $this->streamPosition($records) > $maxBytes) {
                throw new OverflowException('The JSON export exceeds its size limit.');
            }
            rewind($records);
            if (stream_copy_to_stream($records, $handle) === false) {
                throw new RuntimeException('The export records could not be copied.');
            }
            $includeContinuity = $this->departedCreator || (string) $profile->owner_user_id === (string) $viewer->getKey();
            $this->writeBytes($handle, "\n],\n\"trusted_contacts\":[", $maxBytes);
            $this->writeJsonRows($handle, $includeContinuity ? $this->trustedContactRows($profile) : [], $maxBytes);
            $this->writeBytes($handle, "],\n\"legacy_access_requests\":[", $maxBytes);
            $this->writeJsonRows($handle, $includeContinuity ? $this->legacyAccessRequestRows($profile) : [], $maxBytes);
            $this->writeBytes($handle, "],\n\"attachments\":[", $maxBytes);
            $attachmentIds = $this->writeJsonRows($handle, $this->attachmentManifest($profile, $viewer, $recordIds), $maxBytes);
            $this->writeBytes($handle, "],\n\"activity\":[", $maxBytes);
            $activityIds = $this->writeJsonRows($handle, $this->activities($profile, $viewer, $recordIds), $maxBytes);
            $this->writeBytes($handle, ']}', $maxBytes);

            return new ProfileExportManifest((string) $profile->getKey(), (string) $viewer->getKey(), $recordIds, $attachmentIds, $activityIds, array_values(array_unique($partyIds)));
        } finally {
            fclose($records);
        }
    }

    /** @return Generator<int, array<string, mixed>> */
    private function trustedContactRows(FinancialProfile $profile): Generator
    {
        foreach (TrustedContact::query()->where('financial_profile_id', $profile->getKey())->oldest('created_at')->oldest('id')->lazy(200) as $contact) {
            yield [
                'id' => $contact->getKey(),
                'name' => $contact->name,
                'email' => $contact->email,
                'status' => $contact->status->value,
                'verified_at' => $contact->verified_at?->toIso8601String(),
                'last_reviewed_at' => $contact->last_reviewed_at?->toIso8601String(),
                'review_due_at' => $contact->review_due_at?->toIso8601String(),
            ];
        }
    }

    /** @return Generator<int, array<string, mixed>> */
    private function legacyAccessRequestRows(FinancialProfile $profile): Generator
    {
        foreach (LegacyAccessRequest::query()->where('financial_profile_id', $profile->getKey())->with('decider')->oldest('created_at')->oldest('id')->lazy(200) as $request) {
            yield [
                'id' => $request->getKey(),
                'trusted_contact_id' => $request->trusted_contact_id,
                'status' => $request->status->value,
                'reason' => $request->reason,
                'proof_reference' => $request->proof_reference,
                'access_expires_at' => $request->access_expires_at?->toIso8601String(),
                'decided_by_name' => $request->decider?->name,
                'decision_note' => $request->decision_note,
                'decided_at' => $request->decided_at?->toIso8601String(),
            ];
        }
    }

    /**
     * @param  resource  $handle
     * @param  iterable<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function writeJsonRows($handle, iterable $rows, int $maxBytes): array
    {
        $first = true;
        $ids = [];
        foreach ($rows as $row) {
            $this->writeBytes($handle, ($first ? '' : ',').json_encode($row, JSON_THROW_ON_ERROR), $maxBytes);
            $ids[] = (string) $row['id'];
            $first = false;
        }

        return $ids;
    }

    /** @param resource $handle */
    private function writeBytes($handle, string $contents, int $maxBytes): void
    {
        if ($this->streamPosition($handle) + strlen($contents) > $maxBytes) {
            throw new OverflowException('The JSON export exceeds its size limit.');
        }

        if (fwrite($handle, $contents) !== strlen($contents)) {
            throw new RuntimeException('The export stream could not be written.');
        }
    }

    /** @param resource $handle */
    private function streamPosition($handle): int
    {
        $position = ftell($handle);
        if ($position === false) {
            throw new RuntimeException('The export stream position could not be read.');
        }

        return $position;
    }

    /** @return resource */
    private function temporaryStream()
    {
        $handle = fopen('php://temp', 'w+');
        if ($handle === false) {
            throw new RuntimeException('The export stream could not be opened.');
        }

        return $handle;
    }

    /**
     * @param  list<string>  $recordIds
     * @return array<string, mixed>
     */
    private function header(FinancialProfile $profile, User $viewer, array $recordIds, bool $restorable): array
    {
        return [
            'version' => 3,
            'restorable' => ! $this->departedCreator && $restorable,
            'profile' => [
                'id' => $profile->getKey(),
                'name' => $this->departedCreator ? __('app.private_recovery_title') : $profile->name,
                'base_currency' => $profile->base_currency,
                'country_code' => $profile->country_code,
                'timezone' => $profile->timezone,
                'interest_free_mode' => $profile->interest_free_mode,
                'show_hijri' => $profile->show_hijri,
                'entitlement' => $this->departedCreator || (string) $profile->owner_user_id === (string) $viewer->getKey() ? $this->entitlementData($profile) : null,
            ],
            'totals' => $this->totals($profile, $viewer, $recordIds),
            ...($this->departedCreator ? ['private_directory' => $this->privateDirectory($profile, $viewer), 'recovery_scope' => 'departed_creator'] : []),
        ];
    }

    /** @return array<string, mixed>|null */
    private function entitlementData(FinancialProfile $profile): ?array
    {
        $entitlement = ProfileEntitlement::query()->where('financial_profile_id', $profile->getKey())->first();

        return $entitlement === null ? null : [
            'tier' => $entitlement->tier->value,
            'status' => $entitlement->status->value,
            'current_period_ends_at' => $entitlement->current_period_ends_at?->toIso8601String(),
            'provider_reference' => $entitlement->provider_reference,
        ];
    }

    /** @return Generator<int, Collection<int, Record>> */
    private function recordBatches(FinancialProfile $profile, User $viewer): Generator
    {
        $ids = $this->visibleRecords($profile, $viewer)->oldest('created_at')->oldest('id')->pluck('records.id');
        $snapshotIds = array_values($ids->all());

        foreach ($ids->chunk(200) as $batch) {
            $records = $this->visibleRecords($profile, $viewer)
                ->whereKey($batch->all())
                ->with([
                    'partyLinks.party',
                    'creator',
                    'shares.creator',
                    'obligations.moneySubject',
                    'obligations.quantitySubject',
                    'obligations.commitmentSubject',
                    'obligations.recurrence',
                    'obligations.chargeTerms.fixedTotalAgreedBy',
                    'obligations.shares.party',
                    'obligations.instalments.allocations',
                    'obligations.reminders',
                    'obligations.moneyMovements' => function (Relation $query) use ($profile, $viewer, $snapshotIds): void {
                        $query->whereIn('status', [MovementStatus::Confirmed->value, MovementStatus::Voided->value])->with([
                            'attachments',
                            'linkedMovement' => function (Relation $linked) use ($profile, $viewer, $snapshotIds): void {
                                $linked->whereIn('obligation_id', $this->visibleObligationIds($profile, $viewer, $snapshotIds))
                                    ->whereIn('status', [MovementStatus::Confirmed->value, MovementStatus::Voided->value]);
                            },
                        ]);
                    },
                    'obligations.quantityReturns' => function (Relation $query): void {
                        $query->whereIn('status', [MovementStatus::Confirmed->value, MovementStatus::Voided->value])->with('attachments');
                    },
                ])
                ->oldest('created_at')
                ->oldest('id')
                ->get();

            if ($records->count() !== $batch->count()) {
                throw new RuntimeException('The visible records changed while generating the export.');
            }

            if ($this->departedCreator) {
                foreach ($records as $record) {
                    $this->assertPrivateParticipants($record, $viewer);
                }
            }

            yield $records;
        }
    }

    private function assertPrivateParticipants(Record $record, User $viewer): void
    {
        foreach ($record->partyLinks as $link) {
            if ($link->party === null || $link->party->private_owner_id !== $viewer->getKey() || $link->party->profile_id !== $record->profile_id) {
                throw new RuntimeException('The private recovery archive contains an invalid participant.');
            }
        }
        foreach ($record->obligations as $obligation) {
            foreach ($obligation->shares as $share) {
                if ($share->party->private_owner_id !== $viewer->getKey() || $share->party->profile_id !== $record->profile_id) {
                    throw new RuntimeException('The private recovery archive contains an invalid participant.');
                }
            }
        }
    }

    /**
     * @param  Collection<int, Record>  $records
     * @param  array<string, array{id: string, name: string, kind: string, status: string, visibility: string}>  $parties
     */
    private function collectParties(Collection $records, array &$parties): void
    {
        foreach ($records as $record) {
            foreach ($record->partyLinks as $link) {
                if ($link->party instanceof Party) {
                    $parties[(string) $link->party->getKey()] = [
                        'id' => (string) $link->party->getKey(),
                        'name' => $link->party->display_name,
                        'kind' => $link->party->kind->value,
                        'status' => $link->party->status->value,
                        'visibility' => $link->party->private_owner_id === null ? 'shared' : 'private',
                    ];
                }
            }
            foreach ($record->obligations as $obligation) {
                foreach ($obligation->shares as $share) {
                    $parties[(string) $share->party->getKey()] = [
                        'id' => (string) $share->party->getKey(),
                        'name' => $share->party->display_name,
                        'kind' => $share->party->kind->value,
                        'status' => $share->party->status->value,
                        'visibility' => $share->party->private_owner_id === null ? 'shared' : 'private',
                    ];
                }
            }
        }
    }

    private function hasCompleteOffsetPairs(Record $record): bool
    {
        foreach ($record->obligations as $obligation) {
            foreach ($obligation->moneyMovements as $movement) {
                if ($movement->entry === MoneyEntry::Offset && $movement->linkedMovement === null) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function record(Record $record): array
    {
        return [
            'id' => $record->getKey(),
            'title' => $record->title,
            'note' => $record->note,
            'is_archived' => $record->is_archived,
            'is_handover_shared' => $record->is_handover_shared,
            'visibility' => $record->visibility->value,
            'created_by_name' => $record->creator->name ?? ($record->created_by === null ? null : __('app.deleted_account')),
            'parties' => $record->partyLinks->sortBy('id')->map(fn (RecordParty $link): array => [
                'id' => $link->party?->getKey(),
                'name' => $link->party?->display_name,
                'kind' => $link->party?->kind->value,
                'role' => $link->role->value,
                'is_primary' => $link->is_primary,
            ])->values()->all(),
            'shares' => $record->shares->map(fn (RecordShare $share): array => [
                'id' => $share->getKey(),
                'created_by_name' => $share->creator->name ?? __('app.deleted_account'),
                'expires_at' => $share->expires_at->toIso8601String(),
                'acknowledged_at' => $share->acknowledged_at?->toIso8601String(),
                'acknowledged_name' => $share->acknowledged_name,
                'acknowledged_hash' => $share->acknowledged_hash,
                'acknowledged_snapshot' => $share->acknowledged_snapshot,
                'disputed_at' => $share->disputed_at?->toIso8601String(),
                'disputed_obligation_id' => $share->disputed_obligation_id,
                'disputed_name' => $share->disputed_name,
                'dispute_note' => $share->dispute_note,
                'recipient_party_id' => $share->recipient_party_id,
                'recipient_name' => $share->recipient_name ?? $share->recipientParty?->display_name,
                'recipient_email_snapshot' => $share->recipient_email_snapshot,
                'verification_generation' => $share->verification_generation,
                'verification_resends' => $share->verification_resends,
                'verification_window_started_at' => $share->verification_window_started_at?->toIso8601String(),
                'verification_level' => $share->verification_level->value,
                'verified_at' => $share->verified_at?->toIso8601String(),
                'disputed_aspect' => $share->disputed_aspect?->value,
                'disputed_amount_minor' => $share->disputed_amount_minor,
                'disputed_currency' => $share->disputed_currency,
                'disputed_claimed_on' => $share->disputed_claimed_on?->toDateString(),
                'disputed_resolved_at' => $share->disputed_resolved_at?->toIso8601String(),
                'disputed_resolved_by_name' => $share->disputeResolver?->name,
                'dispute_resolution_note' => $share->dispute_resolution_note,
            ])->values()->all(),
            'proposals' => $record->proposals->map(fn (RecordProposal $proposal): array => [
                'id' => $proposal->getKey(),
                'obligation_id' => $proposal->obligation_id,
                'origin' => $proposal->origin->value,
                'originator_name' => $proposal->originator_name,
                'originator_share_id' => $proposal->originator_share_id,
                'recipient_party_id' => $proposal->recipient_party_id,
                'kind' => $proposal->kind->value,
                'status' => $proposal->status->value,
                'terms' => $proposal->terms,
                'terms_hash' => $proposal->terms_hash,
                'rationale' => $proposal->rationale,
                'version' => $proposal->version,
                'supersedes_id' => $proposal->supersedes_id,
                'expires_at' => $proposal->expires_at->toIso8601String(),
                'responded_name' => $proposal->responded_name,
                'responded_at' => $proposal->responded_at?->toIso8601String(),
                'applied_at' => $proposal->applied_at?->toIso8601String(),
                'consents' => $proposal->consents->map(fn (ProposalConsent $consent): array => [
                    'party_id' => $consent->party_id,
                    'name' => $consent->name,
                    'level' => $consent->level->value,
                    'channel_note' => $consent->channel_note,
                    'consented_at' => $consent->consented_at->toIso8601String(),
                    'origin_share_id' => $consent->origin_share_id,
                ])->values()->all(),
            ])->values()->all(),
            'obligations' => $record->obligations->map(fn (Obligation $obligation): array => $this->obligation($obligation))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function obligation(Obligation $obligation): array
    {
        /** @var numeric-string $returned */
        $returned = '0.0000';
        if ($obligation->quantitySubject !== null) {
            foreach ($obligation->quantityReturns as $return) {
                if ($return->status === MovementStatus::Confirmed) {
                    /** @var numeric-string $quantity */
                    $quantity = $return->quantity;
                    $returned = bcadd($returned, $quantity, 4);
                }
            }
        }

        return [
            'id' => $obligation->getKey(),
            'title' => $obligation->title,
            'direction' => $obligation->direction->value,
            'status' => $obligation->status->value,
            'closure_reason' => $obligation->closure_reason?->value,
            'subject_type' => $obligation->subject_type->value,
            'kind' => $obligation->kind->value,
            'activated_at' => $obligation->activated_at?->toIso8601String(),
            'activation_note' => $obligation->activation_note,
            'parent_obligation_id' => $obligation->parent_obligation_id,
            'occurrence_sequence' => $obligation->occurrence_sequence,
            'pause_until_on' => $obligation->pause_until_on?->toDateString(),
            'recurrence' => $obligation->recurrence === null ? null : [
                'frequency' => $obligation->recurrence->frequency->value,
                'interval_count' => $obligation->recurrence->interval_count,
                'due_adjustment' => $obligation->recurrence->due_adjustment->value,
                'occurrence_amount_minor' => $obligation->recurrence->occurrence_amount_minor,
                'currency' => $obligation->recurrence->currency,
                'start_on' => $obligation->recurrence->start_on->toDateString(),
                'end_on' => $obligation->recurrence->end_on?->toDateString(),
                'generated_through_sequence' => $obligation->recurrence->generated_through_sequence,
            ],
            'due_on' => $obligation->due_on?->toDateString(),
            'currency' => $obligation->moneySubject?->currency,
            'quantity' => $obligation->quantitySubject === null ? null : [
                'name' => $obligation->quantitySubject->name,
                'total' => $obligation->quantitySubject->total,
                'returned' => $returned,
                'unit' => $obligation->quantitySubject->unit,
                'is_fractionable' => $obligation->quantitySubject->is_fractionable,
            ],
            'commitment' => $obligation->commitmentSubject === null ? null : [
                'done_criteria' => $obligation->commitmentSubject->done_criteria,
                'completed_at' => $obligation->commitmentSubject->completed_at?->toIso8601String(),
                'completion_note' => $obligation->commitmentSubject->completion_note,
            ],
            'charge_terms' => $obligation->chargeTerms === null ? null : [
                'mode' => $obligation->chargeTerms->mode,
                'kind' => $obligation->chargeTerms->kind,
                'rate' => $obligation->chargeTerms->rate,
                'basis' => $obligation->chargeTerms->basis,
                'period' => $obligation->chargeTerms->period,
                'grace_days' => $obligation->chargeTerms->grace_days,
                'cap_minor' => $obligation->chargeTerms->cap_minor,
                'total_payable_minor' => $obligation->chargeTerms->total_payable_minor,
                'penalty_kind' => $obligation->chargeTerms->penalty_kind,
                'penalty_value' => $obligation->chargeTerms->penalty_value,
                'allocation_order' => $obligation->chargeTerms->allocation_order,
                'is_formal' => $obligation->chargeTerms->is_formal,
                'next_charge_on' => $obligation->chargeTerms->next_charge_on?->toDateString(),
                'last_charge_on' => $obligation->chargeTerms->last_charge_on?->toDateString(),
                'fixed_total_agreed_upfront_at' => $obligation->chargeTerms->fixed_total_agreed_upfront_at?->toIso8601String(),
                'fixed_total_agreed_upfront_by_name' => $obligation->chargeTerms->fixedTotalAgreedBy->name ?? ($obligation->chargeTerms->fixed_total_agreed_upfront_by === null ? null : __('app.deleted_account')),
                'fixed_total_posted_at' => $obligation->chargeTerms->fixed_total_posted_at?->toIso8601String(),
            ],
            'obligation_shares' => $obligation->shares->map(fn (ObligationShare $share): array => [
                'party_id' => $share->party_id,
                'party_name' => $share->party->display_name,
                'party_kind' => $share->party->kind->value,
                'share_bps' => $share->share_bps,
                'mode' => $share->mode->value,
                'fixed_minor' => $share->fixed_minor,
                'baseline_minor' => $share->baseline_minor,
            ])->values()->all(),
            'instalments' => $obligation->instalments->map(fn (Instalment $instalment): array => [
                'id' => $instalment->getKey(),
                'sequence' => $instalment->sequence,
                'due_on' => $instalment->due_on->toDateString(),
                'amount_minor' => $instalment->amount_minor,
                'currency' => $instalment->currency,
                'paid_minor' => $instalment->paid_minor,
                'allocations' => $instalment->allocations->map(static fn (InstalmentAllocation $allocation): array => [
                    'movement_id' => $allocation->money_movement_id,
                    'amount_minor' => $allocation->amount_minor,
                ])->values()->all(),
            ])->values()->all(),
            ...($this->departedCreator ? ['reminders' => $obligation->reminders->map(static fn (Reminder $reminder): array => [
                'id' => $reminder->getKey(),
                'remind_on' => $reminder->remind_on->toDateString(),
                'snoozed_until' => $reminder->snoozed_until?->toDateString(),
                'channel' => $reminder->channel->value,
                'status' => $reminder->status->value,
            ])->values()->all()] : []),
            'confirmed_movements' => $obligation->moneyMovements->map(fn (MoneyMovement $movement): array => [
                'id' => $movement->getKey(),
                'attributed_party_id' => $movement->party_id,
                'entry' => $movement->entry->value,
                'status' => $movement->status->value,
                'amount_minor' => $movement->amount_minor,
                'currency' => $movement->currency,
                'occurred_on' => $movement->occurred_on->toDateString(),
                'note' => $movement->note,
                'void_reason' => $movement->void_reason,
                'period_key' => $movement->period_key,
                'source_reference' => $movement->source_reference,
                'verification_level' => $movement->verification_level->value,
                'calculation' => $movement->calculation,
                'linked_movement_id' => $movement->linkedMovement?->getKey(),
                'attachments' => $movement->attachments->modelKeys(),
            ])->values()->all(),
            'confirmed_returns' => $obligation->quantityReturns->map(fn (QuantityReturn $return): array => [
                'id' => $return->getKey(),
                'quantity' => $return->quantity,
                'occurred_on' => $return->occurred_on->toDateString(),
                'note' => $return->note,
                'status' => $return->status->value,
                'void_reason' => $return->void_reason,
                'attachments' => $return->attachments->modelKeys(),
            ])->values()->all(),
        ];
    }

    /**
     * @param  list<string>  $recordIds
     * @return Generator<int, array<string, mixed>>
     */
    private function attachmentManifest(FinancialProfile $profile, User $viewer, array $recordIds): Generator
    {
        foreach ($this->attachmentQuery($profile, $viewer, $recordIds)
            ->where('attachments.quarantine_status', '!=', 'scan_rejected')
            ->oldest('created_at')
            ->oldest('id')
            ->lazy(200) as $attachment) {
            yield [
                'id' => $attachment->getKey(),
                'parent_type' => $attachment->attachable_type,
                'parent_id' => $attachment->attachable_id,
                'original_name' => $attachment->original_name,
                'mime' => $attachment->mime,
                'size_bytes' => $attachment->size_bytes,
                'category' => $attachment->category->value,
                'content_hash' => $attachment->content_hash,
                'provenance' => $attachment->provenance->value,
                'is_shared' => $attachment->is_shared,
                'quarantine_status' => $attachment->quarantine_status->value,
                'link_url' => $attachment->link_url,
                'created_at' => $attachment->created_at->toIso8601String(),
                'url' => $this->departedCreator ? null : URL::temporarySignedRoute('attachments.download', now()->addDays(7), [
                    'profile' => $profile,
                    'attachment' => $attachment,
                ]),
            ];
        }
    }

    /**
     * @param  list<string>  $recordIds
     * @return Generator<int, array<string, mixed>>
     */
    private function activities(FinancialProfile $profile, User $viewer, array $recordIds): Generator
    {
        foreach ($this->activityQuery($profile, $viewer, $recordIds)
            ->with('actor')
            ->oldest('occurred_at')
            ->oldest('id')
            ->lazy(200) as $activity) {
            yield [
                'id' => $activity->getKey(),
                'action' => $activity->action,
                'subject_type' => $activity->subject_type,
                'subject_id' => $activity->subject_id,
                'actor' => $activity->actor->name ?? ($activity->actor_user_id === null ? null : __('app.deleted_account')),
                'before' => $this->visibleActivityData($activity->before, $profile, $viewer, $recordIds),
                'after' => $this->visibleActivityData($activity->after, $profile, $viewer, $recordIds),
                'occurred_at' => $activity->occurred_at->toIso8601String(),
            ];
        }
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @param  list<string>  $recordIds
     * @return array<string, mixed>|null
     */
    private function visibleActivityData(?array $data, FinancialProfile $profile, User $viewer, array $recordIds): ?array
    {
        $linkedId = $data['paired_movement_id'] ?? null;
        if (is_string($linkedId) && ! MoneyMovement::query()
            ->whereKey($linkedId)
            ->whereIn('obligation_id', $this->visibleObligationIds($profile, $viewer, $recordIds))
            ->exists()) {
            $data['paired_movement_id'] = null;
        }

        return $data;
    }

    /** @return Builder<Record> */
    private function visibleRecords(FinancialProfile $profile, User $viewer): Builder
    {
        return $this->departedCreator
            ? $this->recordVisibilityQuery->forDepartedCreator($profile, $viewer)
            : $this->recordVisibilityQuery->forProfile($profile, $viewer);
    }

    /**
     * @param  list<string>|null  $snapshotIds
     * @return Builder<Record>
     */
    private function visibleRecordIds(FinancialProfile $profile, User $viewer, ?array $snapshotIds = null): Builder
    {
        $records = $this->visibleRecords($profile, $viewer)->select('records.id');

        return $snapshotIds === null ? $records : $this->recordVisibilityQuery->withinIds($records, $snapshotIds);
    }

    /**
     * @param  list<string>|null  $snapshotIds
     * @return Builder<Obligation>
     */
    private function visibleObligationIds(FinancialProfile $profile, User $viewer, ?array $snapshotIds = null): Builder
    {
        return Obligation::query()
            ->whereIn('record_id', $this->visibleRecordIds($profile, $viewer, $snapshotIds))
            ->select('obligations.id');
    }

    /**
     * @param  list<string>|null  $snapshotIds
     * @return Builder<Attachment>
     */
    private function attachmentQuery(FinancialProfile $profile, User $viewer, ?array $snapshotIds = null): Builder
    {
        return $this->attachmentVisibilityQuery->forRecords($profile, $this->visibleRecordIds($profile, $viewer, $snapshotIds), ! $this->departedCreator);
    }

    /**
     * @param  list<string>|null  $snapshotIds
     * @return Builder<ActivityEntry>
     */
    private function activityQuery(FinancialProfile $profile, User $viewer, ?array $snapshotIds = null): Builder
    {
        $recordIds = $this->visibleRecordIds($profile, $viewer, $snapshotIds);
        $obligationIds = $this->visibleObligationIds($profile, $viewer, $snapshotIds);
        $chargeTermIds = ObligationChargeTerm::query()->whereIn('obligation_id', clone $obligationIds)->select('obligation_charge_terms.obligation_id');
        $recordPartyIds = RecordParty::query()->whereIn('record_id', clone $recordIds)->select('record_parties.id');
        $movementIds = MoneyMovement::query()->whereIn('obligation_id', clone $obligationIds)->select('money_movements.id');
        $returnIds = QuantityReturn::query()->whereIn('obligation_id', clone $obligationIds)->select('quantity_returns.id');
        $reminderIds = Reminder::query()->whereIn('obligation_id', clone $obligationIds)->select('reminders.id');
        $shareIds = RecordShare::query()->whereIn('record_id', clone $recordIds)->select('record_shares.id');
        $attachmentIds = $this->attachmentQuery($profile, $viewer, $snapshotIds)->withTrashed()->select('attachments.id');
        $partyIds = $this->departedCreator
            ? $this->privateParties($profile, $viewer)->select('parties.id')
            : $profile->parties()->visibleTo($viewer)->select('parties.id');
        $partyContactIds = PartyContact::query()->whereIn('party_id', clone $partyIds)->select('id');
        $destinationIds = PaymentDestination::query()->whereIn('party_id', clone $partyIds)->select('id');
        $relationshipIds = PartyRelationship::query()->whereIn('from_party_id', clone $partyIds)->whereIn('to_party_id', clone $partyIds)->select('id');
        $planIds = RepaymentPlan::query()->generatedBy($viewer)
            ->whereHas('budgetPeriod', fn (Builder $periods): Builder => $periods->where('profile_id', $profile->getKey()))
            ->select('repayment_plans.id');
        $workspaceSubjectTypes = [
            (new ExchangeRate)->getMorphClass(),
        ];
        if (app(ProfileAccess::class)->can($viewer, $profile, [MemberRole::Owner])) {
            $workspaceSubjectTypes = array_merge($workspaceSubjectTypes, [
                (new ApiToken)->getMorphClass(),
                (new FinancialProfile)->getMorphClass(),
                (new ProfileInvite)->getMorphClass(),
                (new ProfileMember)->getMorphClass(),
            ]);
        }

        return ActivityEntry::query()->where('activity_entries.profile_id', $profile->getKey())
            ->where(function (Builder $query) use ($workspaceSubjectTypes, $planIds, $recordIds, $obligationIds, $chargeTermIds, $recordPartyIds, $movementIds, $returnIds, $reminderIds, $shareIds, $attachmentIds, $partyIds, $partyContactIds, $destinationIds, $relationshipIds): void {
                if (! $this->departedCreator) {
                    $query->whereIn('subject_type', $workspaceSubjectTypes)
                        ->orWhere(function (Builder $subject) use ($planIds): void {
                            $subject->where('subject_type', (new RepaymentPlan)->getMorphClass())
                                ->whereIn('subject_id', $planIds);
                        });
                }
                $query->orWhere(function (Builder $visible) use ($recordIds, $obligationIds, $chargeTermIds, $recordPartyIds, $movementIds, $returnIds, $reminderIds, $shareIds, $attachmentIds, $partyIds, $partyContactIds, $destinationIds, $relationshipIds): void {
                    $visible->where(function (Builder $subjects) use ($recordIds, $obligationIds, $chargeTermIds, $recordPartyIds, $movementIds, $returnIds, $reminderIds, $shareIds, $attachmentIds, $partyIds, $partyContactIds, $destinationIds, $relationshipIds): void {
                        $subjects->where(function (Builder $subject) use ($recordIds): void {
                            $subject->where('subject_type', (new Record)->getMorphClass())
                                ->whereIn('subject_id', clone $recordIds);
                        })->orWhere(function (Builder $subject) use ($obligationIds): void {
                            $subject->whereIn('subject_type', [
                                (new Obligation)->getMorphClass(),
                                (new CommitmentSubject)->getMorphClass(),
                            ])->whereIn('subject_id', clone $obligationIds);
                        })->orWhere(function (Builder $subject) use ($chargeTermIds): void {
                            $subject->where('subject_type', (new ObligationChargeTerm)->getMorphClass())
                                ->whereIn('subject_id', clone $chargeTermIds);
                        })->orWhere(function (Builder $subject) use ($recordPartyIds): void {
                            $subject->where('subject_type', (new RecordParty)->getMorphClass())
                                ->whereIn('subject_id', clone $recordPartyIds);
                        })->orWhere(function (Builder $subject) use ($movementIds): void {
                            $subject->where('subject_type', (new MoneyMovement)->getMorphClass())
                                ->whereIn('subject_id', clone $movementIds);
                        })->orWhere(function (Builder $subject) use ($returnIds): void {
                            $subject->where('subject_type', (new QuantityReturn)->getMorphClass())
                                ->whereIn('subject_id', clone $returnIds);
                        })->orWhere(function (Builder $subject) use ($reminderIds): void {
                            $subject->where('subject_type', (new Reminder)->getMorphClass())
                                ->whereIn('subject_id', clone $reminderIds);
                        })->orWhere(function (Builder $subject) use ($shareIds): void {
                            $subject->where('subject_type', (new RecordShare)->getMorphClass())
                                ->whereIn('subject_id', clone $shareIds);
                        })->orWhere(function (Builder $subject) use ($attachmentIds): void {
                            $subject->where('subject_type', (new Attachment)->getMorphClass())
                                ->whereIn('subject_id', clone $attachmentIds);
                        })->orWhere(function (Builder $subject) use ($partyIds): void {
                            $subject->where('subject_type', (new Party)->getMorphClass())->whereIn('subject_id', clone $partyIds);
                        })->orWhere(function (Builder $subject) use ($partyContactIds): void {
                            $subject->where('subject_type', (new PartyContact)->getMorphClass())->whereIn('subject_id', clone $partyContactIds);
                        })->orWhere(function (Builder $subject) use ($destinationIds): void {
                            $subject->where('subject_type', (new PaymentDestination)->getMorphClass())->whereIn('subject_id', clone $destinationIds);
                        })->orWhere(function (Builder $subject) use ($relationshipIds): void {
                            $subject->where('subject_type', (new PartyRelationship)->getMorphClass())->whereIn('subject_id', clone $relationshipIds);
                        });
                    });
                });
            });
    }

    /**
     * @param  list<string>  $recordIds
     * @return array{to_pay: array<string, int>, to_receive: array<string, int>}
     */
    private function totals(FinancialProfile $profile, User $viewer, array $recordIds): array
    {
        return $this->profileTotals->forRecords($profile, $this->visibleRecordIds($profile, $viewer, $recordIds));
    }

    /** @return Builder<Party> */
    private function privateParties(FinancialProfile $profile, User $viewer): Builder
    {
        return Party::query()->where('profile_id', $profile->getKey())
            ->where('private_owner_id', $viewer->getKey())
            ->whereIn('profile_id', (new DepartedWorkspaceQuery)->forUser($viewer)->select('profile_id'));
    }

    /** @return array<string, mixed> */
    private function privateDirectory(FinancialProfile $profile, User $viewer): array
    {
        $parties = $this->privateParties($profile, $viewer)->with(['contacts', 'paymentDestinations'])->orderBy('id')->get();
        $ids = $parties->modelKeys();

        return [
            'parties' => $parties->map(static fn (Party $party): array => [
                'id' => $party->getKey(),
                'name' => $party->display_name,
                'kind' => $party->kind->value,
                'status' => $party->status->value,
                'contacts' => $party->contacts->map(static fn (PartyContact $contact): array => [
                    'label' => $contact->label,
                    'value' => $contact->value,
                    'is_primary' => $contact->is_primary,
                ])->values()->all(),
                'payment_destinations' => $party->paymentDestinations->map(static fn (PaymentDestination $destination): array => [
                    'kind' => $destination->kind->value,
                    'label' => $destination->label,
                    'details' => $destination->details_encrypted,
                ])->values()->all(),
            ])->values()->all(),
            'relationships' => PartyRelationship::query()
                ->where('profile_id', $profile->getKey())
                ->whereIn('from_party_id', $ids)
                ->whereIn('to_party_id', $ids)
                ->orderBy('id')
                ->get()
                ->map(static fn (PartyRelationship $relationship): array => [
                    'from_party_id' => $relationship->from_party_id,
                    'to_party_id' => $relationship->to_party_id,
                    'kind' => $relationship->kind->value,
                ])->values()->all(),
        ];
    }
}

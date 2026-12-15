<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Imports;

use AIArmada\Addressing\Features\Geography\Api\AreaReferenceReader;
use App\Features\PromiseTracker\Actions\Data\AttachEvidenceData;
use App\Features\PromiseTracker\Actions\Data\ImportProfileExportData;
use App\Features\PromiseTracker\Actions\Data\SaveChargeTermsData;
use App\Features\PromiseTracker\Actions\Evidence\PrepareEvidenceUpload;
use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Domain\Enums\ClosureReason;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\DisputeAspect;
use App\Features\PromiseTracker\Domain\Enums\DueAdjustment;
use App\Features\PromiseTracker\Domain\Enums\EntitlementStatus;
use App\Features\PromiseTracker\Domain\Enums\EntitlementTier;
use App\Features\PromiseTracker\Domain\Enums\EvidenceProvenance;
use App\Features\PromiseTracker\Domain\Enums\LegacyAccessStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\ProposalConsentLevel;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ProposalOrigin;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\RecurrenceFrequency;
use App\Features\PromiseTracker\Domain\Enums\ShareMode;
use App\Features\PromiseTracker\Domain\Enums\ShareVerificationLevel;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use App\Features\PromiseTracker\Domain\Money\Currency;
use App\Features\PromiseTracker\Domain\Quantities\QuantityValidator;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Domain\Queries\ChargeTermsHash;
use App\Features\PromiseTracker\Domain\Queries\MoneyBalanceQuery;
use App\Features\PromiseTracker\Domain\Queries\ProfileArchiveLimits;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Instalment;
use App\Features\PromiseTracker\Models\LegacyAccessRequest;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\ProfileEntitlement;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\ProposalLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;
use ZipArchive;

final readonly class ImportProfileExport
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly ChargeTermsHash $chargeTermsHash,
        private readonly AgreementSnapshot $agreementSnapshot,
        private readonly PrepareEvidenceUpload $prepareUpload,
        private readonly MoneyBalanceQuery $moneyBalanceQuery,
        private readonly ProposalLifecycle $proposalLifecycle,
    ) {}

    public function handle(User $user, ImportProfileExportData $data): FinancialProfile
    {
        $archive = new ZipArchive;
        $archivePath = $data->file->getRealPath();
        if (! is_string($archivePath)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }
        $opened = $archive->open($archivePath);
        if ($opened !== true) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        try {
            $this->validateArchiveSize($archive);
            $json = $archive->getFromName('export.json', ProfileArchiveLimits::MAX_MANIFEST_BYTES + 1);
            if (! is_string($json)) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            if (strlen($json) > ProfileArchiveLimits::MAX_MANIFEST_BYTES) {
                throw ValidationException::withMessages(['file' => __('promises.restore_expanded_too_large')]);
            }
            try {
                $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $payload = $this->validatedPayload($decoded);
            $this->validateArchiveEntries($archive, $payload['attachments']);
            $budget = new ProfileArchiveLimits;
            if (! $budget->add('export.json', strlen($json))) {
                throw ValidationException::withMessages(['file' => __('promises.restore_expanded_too_large')]);
            }

            $writtenPaths = [];

            try {
                return DB::transaction(function () use ($user, $payload, $archive, $budget, &$writtenPaths): FinancialProfile {
                    return $this->restore($user, $payload, $archive, $budget, $writtenPaths);
                });
            } catch (Throwable $exception) {
                foreach ($writtenPaths as $writtenPath) {
                    try {
                        Storage::disk('private')->delete($writtenPath);
                    } catch (Throwable) {
                    }
                }

                throw $exception;
            }
        } finally {
            $archive->close();
        }
    }

    /**
     * @param  array{version: 3, profile: array<string, mixed>, parties: list<array<string, mixed>>, records: list<array<string, mixed>>, trusted_contacts: list<array<string, mixed>>, legacy_access_requests: list<array<string, mixed>>, attachments: list<array<string, mixed>>}  $payload
     * @param  list<string>  $writtenPaths
     */
    private function restore(User $user, array $payload, ZipArchive $archive, ProfileArchiveLimits $budget, array &$writtenPaths): FinancialProfile
    {
        $profilePayload = $payload['profile'];
        $baseCurrency = strtoupper($this->requiredString($profilePayload, 'base_currency'));
        $timezone = $this->requiredString($profilePayload, 'timezone');
        if (! array_key_exists('country_code', $profilePayload)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }
        $country = $this->optionalString($profilePayload, 'country_code');
        if ($country !== null && ! app(AreaReferenceReader::class)->countryExists($country)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        if (! Currency::isSupported($baseCurrency) || ! in_array($timezone, timezone_identifiers_list(), true)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        $profile = $user->financialProfiles()->create([
            'name' => $this->requiredString($profilePayload, 'name').' '.__('promises.restored_suffix'),
            'base_currency' => $baseCurrency,
            'country_code' => $country,
            'timezone' => $timezone,
            'is_archived' => false,
            'interest_free_mode' => $this->optionalBool($profilePayload, 'interest_free_mode', true),
            'show_hijri' => $this->optionalBool($profilePayload, 'show_hijri', false),
        ]);
        $profile->members()->forceCreate([
            'user_id' => $user->getKey(),
            'role' => MemberRole::Owner,
            'accepted_at' => now(),
        ]);

        $entitlementData = $profilePayload['entitlement'] ?? null;
        if (is_array($entitlementData)) {
            $tier = EntitlementTier::tryFrom($this->requiredString($entitlementData, 'tier'));
            $status = EntitlementStatus::tryFrom($this->requiredString($entitlementData, 'status'));
            if ($tier === null || $status === null) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            ProfileEntitlement::query()->create([
                'financial_profile_id' => $profile->getKey(),
                'tier' => $tier,
                'status' => $status,
                'current_period_ends_at' => $this->optionalString($entitlementData, 'current_period_ends_at'),
                'provider_reference' => $this->optionalString($entitlementData, 'provider_reference'),
            ]);
        }

        $partyIds = $this->restoreParties($profile, $user, $payload['parties']);
        $trustedContactIds = $this->restoreTrustedContacts($profile, $user, $payload['trusted_contacts']);
        $maps = [
            'records' => [],
            'obligations' => [],
            'movements' => [],
            'returns' => [],
            'instalments' => [],
            'shares' => [],
            'proposals' => [],
        ];
        $pendingMovementLinks = [];
        $pendingAllocations = [];
        $pendingChargeTerms = [];
        $pendingOccurrences = [];
        /** @var list<array{0: RecordProposal, 1: ProposalKind, 2: array<string, mixed>}> $pendingSettlementTerms */
        $pendingSettlementTerms = [];

        foreach ($payload['records'] as $recordData) {
            $oldRecordId = $this->requiredUuid($recordData, 'id');
            if (isset($maps['records'][$oldRecordId])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $record = $this->restoreRecord($profile, $user, $recordData, $partyIds);
            $maps['records'][$oldRecordId] = $record;

            foreach ($this->listOfArrays($recordData['obligations'] ?? null) as $obligationData) {
                $oldObligationId = $this->requiredUuid($obligationData, 'id');
                if (isset($maps['obligations'][$oldObligationId])) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
                $obligation = $this->restoreObligation($record, $obligationData);
                $maps['obligations'][$oldObligationId] = $obligation;
                $oldParentId = $this->optionalString($obligationData, 'parent_obligation_id');
                if ($oldParentId !== null) {
                    $pendingOccurrences[] = [$obligation, $oldParentId, $obligationData['occurrence_sequence'] ?? null];
                }
                $this->restoreRecurrence($obligation, $obligationData);
                $this->restoreObligationShares($obligation, $obligationData, $partyIds);
                $this->restoreInstalments($obligation, $obligationData, $maps, $pendingAllocations);
                $this->restoreMovements($obligation, $obligationData, $user, $maps, $pendingMovementLinks, $pendingAllocations, $partyIds);
                $this->restoreSubject($obligation, $obligationData);
                $this->restoreReturns($obligation, $obligationData, $user, $maps);
                if (is_array($obligationData['charge_terms'] ?? null)) {
                    $pendingChargeTerms[] = [$obligation, $obligationData['charge_terms']];
                }
            }
            $this->restoreRecordShares($record, $recordData, $user, $maps['obligations'], $partyIds, $maps['shares']);
            $this->restoreRecordProposals($record, $recordData, $user, $maps['obligations'], $partyIds, $maps['shares'], $maps['proposals'], $pendingSettlementTerms);
        }

        $this->restoreLegacyAccessRequests($profile, $user, $payload['legacy_access_requests'], $trustedContactIds);

        try {
            $this->moneyBalanceQuery->forObligations(array_values(array_map(
                static fn (Obligation $obligation): string => (string) $obligation->getKey(),
                $maps['obligations'],
            )));
        } catch (ValidationException) {
            throw ValidationException::withMessages(['file' => __('promises.money_range_exceeded')]);
        }
        $this->restoreMovementLinks($pendingMovementLinks, $maps['movements']);
        $this->restoreOccurrenceLinks($pendingOccurrences, $maps['obligations']);
        $this->restoreInstalmentAllocations($pendingAllocations, $maps['movements'], $maps['instalments']);
        $this->restoreChargeTerms($pendingChargeTerms);
        foreach ($pendingSettlementTerms as [$pendingProposal, $pendingKind, $rawTerms]) {
            $pendingObligation = $pendingProposal->obligation;
            $remappedTerms = $rawTerms;
            if ($pendingKind === ProposalKind::TriPartySettlement) {
                $remappedTerms = $this->remapSettlementTerms($rawTerms, $maps['obligations']);
            } elseif ($pendingKind === ProposalKind::AlternateSettlement) {
                $remappedTerms = $this->remapAlternateSettlementTerms($rawTerms, $maps['obligations']);
            }
            foreach (['required_from_party_id', 'required_to_party_id'] as $partyKey) {
                $rawPartyId = $remappedTerms[$partyKey] ?? null;
                if ($rawPartyId === null) {
                    continue;
                }
                $mappedParty = is_string($rawPartyId) ? ($partyIds[$rawPartyId] ?? null) : null;
                if (! $mappedParty instanceof Party) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
                $remappedTerms[$partyKey] = (string) $mappedParty->getKey();
            }
            $pendingProposal->forceFill([
                'terms' => $remappedTerms,
                'terms_hash' => $this->proposalLifecycle->termsHash($pendingObligation, $pendingKind, $remappedTerms),
            ])->save();
        }

        $this->restoreAttachments(
            $profile,
            $user,
            $this->requiredString($profilePayload, 'id'),
            $payload['attachments'],
            $maps,
            $archive,
            $budget,
            $writtenPaths,
        );
        $this->activityLogger->record(
            $profile,
            $user,
            $profile,
            'profile_restored',
            after: ['source_profile_name' => $profilePayload['name']],
        );

        return $profile;
    }

    /** @return array{version: 3, profile: array<string, mixed>, parties: list<array<string, mixed>>, records: list<array<string, mixed>>, trusted_contacts: list<array<string, mixed>>, legacy_access_requests: list<array<string, mixed>>, attachments: list<array<string, mixed>>} */
    private function validatedPayload(mixed $decoded): array
    {
        if (! is_array($decoded)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }
        if (($decoded['version'] ?? null) !== 3) {
            throw ValidationException::withMessages(['file' => __('promises.restore_version_unsupported')]);
        }

        if (($decoded['restorable'] ?? null) === false) {
            throw ValidationException::withMessages(['file' => __('promises.restore_export_partial')]);
        }

        if (($decoded['restorable'] ?? null) !== true || ! is_array($decoded['profile'] ?? null)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        return [
            'version' => 3,
            'profile' => $decoded['profile'],
            'parties' => $this->listOfArrays($decoded['parties'] ?? null),
            'records' => $this->listOfArrays($decoded['records'] ?? null),
            'trusted_contacts' => $this->listOfArrays($decoded['trusted_contacts'] ?? null),
            'legacy_access_requests' => $this->listOfArrays($decoded['legacy_access_requests'] ?? null),
            'attachments' => $this->listOfArrays($decoded['attachments'] ?? null),
        ];
    }

    private function validateArchiveSize(ZipArchive $archive): void
    {
        if ($archive->numFiles > ProfileArchiveLimits::MAX_ENTRIES) {
            throw ValidationException::withMessages(['file' => __('promises.restore_expanded_too_large')]);
        }
        $limits = new ProfileArchiveLimits;
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $entry = $archive->statIndex($index);
            if ($entry === false || $entry['size'] < 0) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            if (! $limits->add($entry['name'], $entry['size'])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_expanded_too_large')]);
            }
        }
    }

    /** @param list<array<string, mixed>> $attachments */
    private function validateArchiveEntries(ZipArchive $archive, array $attachments): void
    {
        $allowedEntries = ['export.json' => true];
        $attachmentIds = [];
        foreach ($attachments as $attachment) {
            $id = $this->requiredUuid($attachment, 'id');
            if (isset($attachmentIds[$id])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $attachmentIds[$id] = true;
            if (($attachment['link_url'] ?? null) !== null) {
                $linkUrl = $this->requiredString($attachment, 'link_url');
                if (Validator::make(['linkUrl' => $linkUrl], ['linkUrl' => AttachEvidenceData::rules()['linkUrl']])->fails()) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }

                continue;
            }
            $name = basename($this->requiredString($attachment, 'original_name'));
            $allowedEntries['files/'.$id.'/'.$name] = true;
        }

        for ($index = 0; $index < $archive->numFiles; $index++) {
            $name = $archive->getNameIndex($index);
            if (! is_string($name)
                || str_starts_with($name, '/')
                || preg_match('#(^|/)\.\.(?:/|$)#', $name) === 1
                || ! isset($allowedEntries[$name])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            unset($allowedEntries[$name]);
        }
        if ($allowedEntries !== []) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }
    }

    /** @param list<array<string, mixed>> $parties
     * @return array<string, Party>
     */
    private function restoreParties(FinancialProfile $profile, User $user, array $parties): array
    {
        $partyIds = [];
        foreach ($parties as $partyData) {
            $oldId = $this->requiredUuid($partyData, 'id');
            $kind = PartyKind::tryFrom($this->requiredString($partyData, 'kind'));
            $status = PartyStatus::tryFrom($this->requiredString($partyData, 'status'));
            $visibility = RecordVisibility::tryFrom($this->requiredString($partyData, 'visibility'));
            if ($kind === null || $status === null || $visibility === null || isset($partyIds[$oldId])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $partyIds[$oldId] = $profile->parties()->create([
                'private_owner_id' => $visibility->partyOwnerId($user->getKey()),
                'kind' => $kind,
                'display_name' => $this->requiredString($partyData, 'name'),
                'status' => $status,
            ]);
        }

        return $partyIds;
    }

    /** @param array<string, mixed> $recordData
     * @param  array<string, Party>  $partyIds
     */
    private function restoreRecord(FinancialProfile $profile, User $user, array $recordData, array $partyIds): Record
    {
        $visibility = RecordVisibility::tryFrom($this->requiredString($recordData, 'visibility'));
        if ($visibility === null) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        $record = $profile->records()->create([
            'created_by' => $user->getKey(),
            'title' => $this->requiredString($recordData, 'title'),
            'note' => $this->optionalString($recordData, 'note'),
            'is_archived' => $this->optionalBool($recordData, 'is_archived', false),
            'is_handover_shared' => $this->optionalBool($recordData, 'is_handover_shared', false),
            'visibility' => $visibility,
        ]);

        $links = [];
        foreach ($this->listOfArrays($recordData['parties'] ?? null) as $linkData) {
            $partyId = $partyIds[$this->requiredUuid($linkData, 'id')] ?? null;
            $role = PartyRole::tryFrom($this->requiredString($linkData, 'role'));
            if (! $partyId instanceof Party || $role === null || $partyId->private_owner_id !== $visibility->partyOwnerId($user->getKey())) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $key = $partyId->getKey().':'.$role->value;
            if (isset($links[$key])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $links[$key] = true;

            $record->partyLinks()->create([
                'party_id' => $partyId->getKey(),
                'role' => $role,
                'is_primary' => $this->optionalBool($linkData, 'is_primary', false),
            ]);
        }

        return $record;
    }

    /** @param array<string, mixed> $obligationData */
    private function restoreObligation(Record $record, array $obligationData): Obligation
    {
        $direction = Direction::tryFrom($this->requiredString($obligationData, 'direction'));
        $status = ObligationStatus::tryFrom($this->requiredString($obligationData, 'status'));
        $subjectType = SubjectType::tryFrom($this->requiredString($obligationData, 'subject_type'));
        $closure = ($obligationData['closure_reason'] ?? null) === null
            ? null
            : ClosureReason::tryFrom($this->requiredString($obligationData, 'closure_reason'));
        $kindRaw = $obligationData['kind'] ?? ObligationKind::Fixed->value;
        $kind = is_string($kindRaw) ? ObligationKind::tryFrom($kindRaw) : null;
        if ($direction === null || $status === null || $subjectType === null || $kind === null
            || (($obligationData['closure_reason'] ?? null) !== null && $closure === null)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        return $record->obligations()->create([
            'direction' => $direction,
            'title' => $this->requiredString($obligationData, 'title'),
            'status' => $status,
            'closure_reason' => $closure,
            'subject_type' => $subjectType,
            'due_on' => $this->optionalString($obligationData, 'due_on'),
            'kind' => $kind,
            'activated_at' => $this->optionalString($obligationData, 'activated_at'),
            'activation_note' => $this->optionalString($obligationData, 'activation_note'),
            'pause_until_on' => $this->optionalString($obligationData, 'pause_until_on'),
        ]);
    }

    /** @param array<string, mixed> $obligationData */
    private function restoreRecurrence(Obligation $obligation, array $obligationData): void
    {
        $rule = $obligationData['recurrence'] ?? null;
        if ($rule === null) {
            return;
        }
        if (! is_array($rule) || $obligation->kind !== ObligationKind::Recurring) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        $frequency = RecurrenceFrequency::tryFrom($this->requiredString($rule, 'frequency'));
        $currency = strtoupper($this->requiredString($rule, 'currency'));
        $interval = $this->requiredInt($rule, 'interval_count');
        $amount = $this->requiredInt($rule, 'occurrence_amount_minor');
        $generated = $this->requiredInt($rule, 'generated_through_sequence');
        $adjustmentRaw = $this->optionalString($rule, 'due_adjustment');
        $adjustment = $adjustmentRaw === null ? DueAdjustment::None : DueAdjustment::tryFrom($adjustmentRaw);
        if ($frequency === null || $adjustment === null || ! Currency::isSupported($currency) || $interval < 1 || $interval > 12 || $amount <= 0 || $generated < 0) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        $obligation->recurrence()->create([
            'frequency' => $frequency,
            'interval_count' => $interval,
            'due_adjustment' => $adjustment,
            'occurrence_amount_minor' => $amount,
            'currency' => $currency,
            'start_on' => $this->requiredString($rule, 'start_on'),
            'end_on' => $this->optionalString($rule, 'end_on'),
            'generated_through_sequence' => $generated,
        ]);
    }

    /**
     * @param  list<array{0: Obligation, 1: string, 2: mixed}>  $pending
     * @param  array<string, Obligation>  $obligations
     */
    private function restoreOccurrenceLinks(array $pending, array $obligations): void
    {
        foreach ($pending as [$obligation, $oldParentId, $sequence]) {
            $parent = $obligations[$oldParentId] ?? null;
            if (! $parent instanceof Obligation
                || $parent->record_id !== $obligation->record_id
                || $parent->kind !== ObligationKind::Recurring
                || ! is_int($sequence)
                || $sequence < 1) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $obligation->forceFill(['parent_obligation_id' => $parent->getKey(), 'occurrence_sequence' => $sequence])->save();
        }
    }

    /** @param array<string, mixed> $obligationData */
    private function restoreSubject(Obligation $obligation, array $obligationData): void
    {
        if ($obligation->subject_type === SubjectType::Money) {
            $currency = strtoupper($this->requiredString($obligationData, 'currency'));
            if (! Currency::isSupported($currency)) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $obligation->moneySubject()->create(['currency' => $currency]);
        } elseif ($obligation->subject_type === SubjectType::Quantity) {
            $quantity = $this->arrayValue($obligationData, 'quantity');
            $fractionable = $this->optionalBool($quantity, 'is_fractionable', false);
            $obligation->quantitySubject()->create([
                'name' => $this->requiredString($quantity, 'name'),
                'total' => $this->restoreQuantity($quantity, 'total', $fractionable),
                'unit' => $this->requiredString($quantity, 'unit'),
                'is_fractionable' => $fractionable,
            ]);
        } else {
            $commitment = $this->arrayValue($obligationData, 'commitment');
            $obligation->commitmentSubject()->create([
                'done_criteria' => $this->requiredString($commitment, 'done_criteria'),
                'completed_at' => $this->optionalString($commitment, 'completed_at'),
                'completion_note' => $this->optionalString($commitment, 'completion_note'),
            ]);
        }
    }

    /** @param array<string, mixed> $obligationData
     * @param  array<string, Party>  $partyIds
     */
    private function restoreObligationShares(Obligation $obligation, array $obligationData, array $partyIds): void
    {
        $shares = $this->listOfArrays($obligationData['obligation_shares'] ?? null);
        if ($shares !== [] && $obligation->subject_type !== SubjectType::Money) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        $sharePartyIds = [];
        $shareBpsTotal = 0;
        foreach ($shares as $shareData) {
            $party = $partyIds[$this->requiredUuid($shareData, 'party_id')] ?? null;
            $shareBps = $this->requiredInt($shareData, 'share_bps');
            $modeRaw = $shareData['mode'] ?? ShareMode::Percentage->value;
            $mode = is_string($modeRaw) ? ShareMode::tryFrom($modeRaw) : null;
            $fixedMinor = $shareData['fixed_minor'] ?? null;
            if (! $party instanceof Party || $party->private_owner_id !== $obligation->record->visibility->partyOwnerId((string) $obligation->record->created_by) || $shareBps < 1 || $shareBps > 10000 || in_array($party->getKey(), $sharePartyIds, true) || $mode === null
                || ($mode === ShareMode::Fixed && (! is_int($fixedMinor) || $fixedMinor <= 0))
                || ($mode === ShareMode::Percentage && $fixedMinor !== null)) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $sharePartyIds[] = $party->getKey();
            $shareBpsTotal += $shareBps;
            $obligation->shares()->create(['party_id' => $party->getKey(), 'share_bps' => $shareBps, 'mode' => $mode, 'fixed_minor' => $mode === ShareMode::Fixed ? $fixedMinor : null]);
        }
        if ($shares !== [] && $shareBpsTotal !== 10000) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }
    }

    /**
     * @param  array<string, mixed>  $obligationData
     * @param  array<string, mixed>  $maps
     * @param  list<array{instalment_id: string, data: array<string, mixed>}>  $pendingAllocations
     */
    private function restoreInstalments(Obligation $obligation, array $obligationData, array &$maps, array &$pendingAllocations): void
    {
        $total = 0;
        $sequences = [];
        foreach ($this->listOfArrays($obligationData['instalments'] ?? null) as $instalmentData) {
            $oldId = $this->requiredUuid($instalmentData, 'id');
            $amountMinor = $this->requiredInt($instalmentData, 'amount_minor');
            $paidMinor = $this->requiredInt($instalmentData, 'paid_minor');
            $currency = strtoupper($this->requiredString($instalmentData, 'currency'));
            if (isset($maps['instalments'][$oldId]) || $amountMinor <= 0 || $paidMinor < 0 || $paidMinor > $amountMinor || ! Currency::isSupported($currency)) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            if ($obligation->subject_type !== SubjectType::Money || $currency !== strtoupper($this->requiredString($obligationData, 'currency'))) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            if ($amountMinor > PHP_INT_MAX - $total) {
                throw ValidationException::withMessages(['file' => __('promises.money_range_exceeded')]);
            }
            $total += $amountMinor;
            $sequence = $this->requiredInt($instalmentData, 'sequence');
            if ($sequence < 1 || $sequence > 2147483647 || isset($sequences[$sequence])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $sequences[$sequence] = true;
            $instalment = $obligation->instalments()->create([
                'sequence' => $sequence,
                'due_on' => $this->requiredString($instalmentData, 'due_on'),
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'paid_minor' => $paidMinor,
            ]);
            $maps['instalments'][$oldId] = $instalment;
            foreach ($this->listOfArrays($instalmentData['allocations'] ?? null) as $allocationData) {
                $pendingAllocations[] = ['instalment_id' => $oldId, 'data' => $allocationData];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $obligationData
     * @param  array<string, mixed>  $maps
     * @param  list<array{movement_id: string, linked_movement_id: string}>  $pendingMovementLinks
     * @param  list<array{instalment_id: string, data: array<string, mixed>}>  $pendingAllocations
     * @param  array<string, Party>  $partyIds
     */
    private function restoreMovements(Obligation $obligation, array $obligationData, User $user, array &$maps, array &$pendingMovementLinks, array &$pendingAllocations, array $partyIds): void
    {
        foreach ($this->listOfArrays($obligationData['confirmed_movements'] ?? null) as $movementData) {
            $oldId = $this->requiredUuid($movementData, 'id');
            if (isset($maps['movements'][$oldId])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }

            $entry = MoneyEntry::tryFrom($this->requiredString($movementData, 'entry'));
            $status = MovementStatus::tryFrom($this->requiredString($movementData, 'status'));
            $currency = strtoupper($this->requiredString($movementData, 'currency'));
            $amountMinor = $this->requiredInt($movementData, 'amount_minor');
            if ($entry === null || ! in_array($status, [MovementStatus::Confirmed, MovementStatus::Voided], true)
                || ! Currency::isSupported($currency) || $amountMinor <= 0) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $calculation = $movementData['calculation'] ?? null;
            if ($calculation !== null && ! is_array($calculation)) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $verificationRaw = $this->optionalString($movementData, 'verification_level');
            $verificationLevel = $verificationRaw === null ? VerificationLevel::Unverified : VerificationLevel::tryFrom($verificationRaw);
            if ($verificationLevel === null || $verificationLevel === VerificationLevel::ExternalVerified) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            if (in_array($entry, [MoneyEntry::Forgiveness, MoneyEntry::WriteOff, MoneyEntry::Offset], true)
                && ! in_array($calculation['signed_effect'] ?? null, [-1, 1], true)) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $attributedPartyRaw = $movementData['attributed_party_id'] ?? null;
            $attributedParty = null;
            if ($attributedPartyRaw !== null) {
                if (! is_string($attributedPartyRaw) || ! Str::isUuid($attributedPartyRaw)) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
                $attributedParty = $partyIds[strtolower($attributedPartyRaw)] ?? null;
                if (! $attributedParty instanceof Party || ! $entry->isSettlement()) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
            }
            $movement = $obligation->moneyMovements()->create([
                'party_id' => $attributedParty?->getKey(),
                'entry' => $entry,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'occurred_on' => $this->requiredString($movementData, 'occurred_on'),
                'status' => $status,
                'void_reason' => $this->optionalString($movementData, 'void_reason'),
                'note' => $this->optionalString($movementData, 'note'),
                'recorded_by' => $user->getKey(),
                'period_key' => $this->restoredPeriodKey($movementData['period_key'] ?? null, (string) $obligationData['id'], (string) $obligation->getKey()),
                'source_reference' => $this->optionalString($movementData, 'source_reference'),
                'verification_level' => $verificationLevel,
                'calculation' => $calculation,
            ]);
            $maps['movements'][$oldId] = $movement;
            $linkedId = $movementData['linked_movement_id'] ?? null;
            if ($entry === MoneyEntry::Offset) {
                if (! is_string($linkedId) || ! Str::isUuid($linkedId) || ($calculation['counterparty_agreement_attested'] ?? null) !== true) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }

                $pendingMovementLinks[] = ['movement_id' => $oldId, 'linked_movement_id' => $linkedId];
            } elseif ($linkedId !== null) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $obligationData
     * @param  array<string, mixed>  $maps
     */
    private function restoreReturns(Obligation $obligation, array $obligationData, User $user, array &$maps): void
    {
        $returns = $this->listOfArrays($obligationData['confirmed_returns'] ?? null);
        if ($returns === []) {
            return;
        }
        $subject = $obligation->quantitySubject;
        if ($obligation->subject_type !== SubjectType::Quantity || $subject === null) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }
        /** @var numeric-string $confirmed */
        $confirmed = '0';
        $total = QuantityValidator::positive($subject->total, 'file', $subject->is_fractionable);
        foreach ($returns as $returnData) {
            $oldId = $this->requiredUuid($returnData, 'id');
            $status = MovementStatus::tryFrom($this->requiredString($returnData, 'status'));
            if (isset($maps['returns'][$oldId]) || ! in_array($status, [MovementStatus::Confirmed, MovementStatus::Voided], true)) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $quantity = $this->restoreQuantity($returnData, 'quantity', $subject->is_fractionable);
            if ($status === MovementStatus::Confirmed) {
                $confirmed = bcadd($confirmed, $quantity, 4);
                if (bccomp($confirmed, $total, 4) > 0) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
            }
            $return = $obligation->quantityReturns()->create([
                'quantity' => $quantity,
                'occurred_on' => $this->requiredString($returnData, 'occurred_on'),
                'note' => $this->optionalString($returnData, 'note'),
                'status' => $status,
                'void_reason' => $this->optionalString($returnData, 'void_reason'),
                'recorded_by' => $user->getKey(),
            ]);
            $maps['returns'][$oldId] = $return;
        }
    }

    /** @param list<array{movement_id: string, linked_movement_id: string}> $links
     * @param  array<string, MoneyMovement>  $movements
     */
    private function restoreMovementLinks(array $links, array $movements): void
    {
        $targets = array_column($links, 'linked_movement_id', 'movement_id');

        foreach ($links as $link) {
            $movement = $movements[$link['movement_id']] ?? null;
            $linkedMovement = $movements[$link['linked_movement_id']] ?? null;
            if (! $movement instanceof MoneyMovement
                || ! $linkedMovement instanceof MoneyMovement
                || $movement->obligation_id === $linkedMovement->obligation_id
                || $movement->entry !== MoneyEntry::Offset
                || $linkedMovement->entry !== MoneyEntry::Offset
                || ($targets[$link['linked_movement_id']] ?? null) !== $link['movement_id']
                || $movement->status !== $linkedMovement->status
                || $movement->currency !== $linkedMovement->currency
                || $movement->amount_minor !== $linkedMovement->amount_minor
                || $movement->occurred_on->toDateString() !== $linkedMovement->occurred_on->toDateString()) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }

            $movement->forceFill(['linked_movement_id' => $linkedMovement->getKey()])->save();
        }
    }

    /**
     * @param  list<array{instalment_id: string, data: array<string, mixed>}>  $allocations
     * @param  array<string, MoneyMovement>  $movements
     * @param  array<string, Instalment>  $instalments
     */
    private function restoreInstalmentAllocations(array $allocations, array $movements, array $instalments): void
    {
        $unallocated = [];
        foreach ($instalments as $id => $instalment) {
            $unallocated[$id] = $instalment->paid_minor;
        }
        $remainingMovements = [];
        $pairs = [];

        foreach ($allocations as $allocation) {
            $movementId = $this->requiredUuid($allocation['data'], 'movement_id');
            $instalmentId = $allocation['instalment_id'];
            $movement = $movements[$movementId] ?? null;
            $instalment = $instalments[$instalmentId] ?? null;
            if (! $movement instanceof MoneyMovement || ! $instalment instanceof Instalment
                || $movement->obligation_id !== $instalment->obligation_id
                || $movement->currency !== $instalment->currency
                || $movement->status !== MovementStatus::Confirmed
                || ! $movement->entry->isSettlement()
                || isset($pairs[$instalmentId][$movementId])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $amountMinor = $this->requiredInt($allocation['data'], 'amount_minor');
            $remainingMovements[$movementId] ??= $movement->amount_minor;
            if ($amountMinor <= 0 || $amountMinor > $unallocated[$instalmentId] || $amountMinor > $remainingMovements[$movementId]) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $unallocated[$instalmentId] -= $amountMinor;
            $remainingMovements[$movementId] -= $amountMinor;
            $pairs[$instalmentId][$movementId] = true;
            $instalment->allocations()->create([
                'money_movement_id' => $movement->getKey(),
                'amount_minor' => $amountMinor,
            ]);
        }

        foreach ($unallocated as $amount) {
            if ($amount !== 0) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
        }
    }

    /** @param list<array{0: Obligation, 1: array<string, mixed>}> $terms */
    private function restoreChargeTerms(array $terms): void
    {
        foreach ($terms as [$obligation, $termData]) {
            $mode = $this->requiredString($termData, 'mode');
            $kind = $this->requiredString($termData, 'kind');
            $rate = $this->optionalString($termData, 'rate');
            $basis = $this->optionalString($termData, 'basis');
            $period = $this->optionalString($termData, 'period');
            $graceDays = $this->requiredInt($termData, 'grace_days');
            $cap = $this->optionalInt($termData, 'cap_minor');
            $total = $this->optionalInt($termData, 'total_payable_minor');
            $penaltyKind = $this->requiredString($termData, 'penalty_kind');
            $penalty = $this->optionalInt($termData, 'penalty_value');
            $allocationOrder = $this->requiredString($termData, 'allocation_order');

            $input = compact('mode', 'kind', 'rate', 'basis', 'period', 'graceDays', 'penaltyKind', 'allocationOrder');
            if ($obligation->subject_type !== SubjectType::Money
                || Validator::make($input, Arr::only(SaveChargeTermsData::rules(), array_keys($input)))->fails()
                || ($cap !== null && $cap < 0)
                || ($total !== null && ($total < 0 || $basis !== 'fixed_total'))
                || ($basis === 'fixed_total' && $rate !== null)
                || ($penalty !== null && ($penalty < 1 || $penaltyKind === 'none' || ($penaltyKind === 'percent_of_overdue' && $penalty > 10000)))) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }

            if ($mode === 'auto_apply') {
                $mode = 'auto_propose';
            }
            $terms = $obligation->chargeTerms()->create([
                'mode' => $mode,
                'kind' => $kind,
                'rate' => $rate,
                'basis' => $basis,
                'period' => $period,
                'grace_days' => $graceDays,
                'cap_minor' => $cap,
                'total_payable_minor' => $total,
                'penalty_kind' => $penaltyKind,
                'penalty_value' => $penalty,
                'allocation_order' => $allocationOrder,
                'is_formal' => false,
                'next_charge_on' => $this->optionalString($termData, 'next_charge_on'),
                'last_charge_on' => $this->optionalString($termData, 'last_charge_on'),
                'fixed_total_agreed_upfront_at' => null,
                'fixed_total_agreed_upfront_by' => null,
                'fixed_total_posted_at' => $this->optionalString($termData, 'fixed_total_posted_at'),
            ]);
            $obligation->setRelation('chargeTerms', $terms);
            $terms->forceFill(['terms_hash' => $this->chargeTermsHash->forObligation($obligation)])->save();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $contacts
     * @return array<string, TrustedContact>
     */
    private function restoreTrustedContacts(FinancialProfile $profile, User $user, array $contacts): array
    {
        $map = [];
        foreach ($contacts as $contactData) {
            $oldId = $this->requiredUuid($contactData, 'id');
            if (isset($map[$oldId])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $status = TrustedContactStatus::tryFrom($this->requiredString($contactData, 'status'));
            if ($status === null) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $map[$oldId] = TrustedContact::query()->create([
                'financial_profile_id' => $profile->getKey(),
                'nominated_by' => $user->getKey(),
                'name' => $this->requiredString($contactData, 'name'),
                'email' => $this->requiredString($contactData, 'email'),
                'status' => $status,
                'verified_at' => $status === TrustedContactStatus::Verified ? $this->optionalString($contactData, 'verified_at') : null,
                'last_reviewed_at' => $this->optionalString($contactData, 'last_reviewed_at'),
                'review_due_at' => $this->optionalString($contactData, 'review_due_at'),
            ]);
        }

        return $map;
    }

    /**
     * @param  list<array<string, mixed>>  $requests
     * @param  array<string, TrustedContact>  $trustedContactIds
     */
    private function restoreLegacyAccessRequests(FinancialProfile $profile, User $user, array $requests, array $trustedContactIds): void
    {
        foreach ($requests as $requestData) {
            $contact = $trustedContactIds[$this->requiredUuid($requestData, 'trusted_contact_id')] ?? null;
            $status = LegacyAccessStatus::tryFrom($this->requiredString($requestData, 'status'));
            if ($contact === null || $status === null) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            LegacyAccessRequest::query()->create([
                'financial_profile_id' => $profile->getKey(),
                'trusted_contact_id' => $contact->getKey(),
                'status' => $status,
                'reason' => $this->requiredString($requestData, 'reason'),
                'proof_reference' => $this->requiredString($requestData, 'proof_reference'),
                'access_expires_at' => $this->optionalString($requestData, 'access_expires_at'),
                'decided_by' => null,
                'decision_note' => $this->optionalString($requestData, 'decision_note'),
                'decided_at' => $this->optionalString($requestData, 'decided_at'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $recordData
     * @param  array<string, Obligation>  $obligations
     * @param  array<string, Party>  $partyIds
     * @param  array<string, RecordShare>  $sharesMap
     */
    private function restoreRecordShares(Record $record, array $recordData, User $user, array $obligations, array $partyIds, array &$sharesMap): void
    {
        foreach ($this->listOfArrays($recordData['shares'] ?? null) as $shareData) {
            $oldShareId = $this->requiredUuid($shareData, 'id');
            if (isset($sharesMap[$oldShareId])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $disputedAt = $this->optionalString($shareData, 'disputed_at');
            $disputedObligation = null;
            if ($disputedAt !== null) {
                $disputedObligation = $obligations[$this->requiredUuid($shareData, 'disputed_obligation_id')] ?? null;
                if ($disputedObligation === null || $disputedObligation->record_id !== $record->getKey()) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
            }

            $acknowledgedAt = $this->optionalString($shareData, 'acknowledged_at');
            $acknowledgedHash = null;
            $acknowledgedSnapshot = null;
            if ($acknowledgedAt !== null) {
                $acknowledgedHash = $this->requiredString($shareData, 'acknowledged_hash');
                $acknowledgedSnapshot = $shareData['acknowledged_snapshot'] ?? null;
                if (! is_array($acknowledgedSnapshot) || ! hash_equals($acknowledgedHash, $this->agreementSnapshot->hash($acknowledgedSnapshot))) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
            }

            $aspectRaw = $this->optionalString($shareData, 'disputed_aspect');
            $aspect = $aspectRaw === null ? null : DisputeAspect::tryFrom($aspectRaw);
            if ($aspectRaw !== null && $aspect === null) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $verification = ShareVerificationLevel::tryFrom($this->optionalString($shareData, 'verification_level') ?? ShareVerificationLevel::Claimed->value);
            if ($verification === null) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $recipientRaw = $shareData['recipient_party_id'] ?? null;
            $recipientParty = null;
            if ($recipientRaw !== null) {
                if (! is_string($recipientRaw) || ! Str::isUuid($recipientRaw)) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
                $recipientParty = $partyIds[$recipientRaw] ?? null;
                if ($recipientParty === null) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
            }
            $disputedAmount = $shareData['disputed_amount_minor'] ?? null;
            if ($disputedAmount !== null && (! is_int($disputedAmount) || $disputedAmount < 0)) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }

            $sharesMap[$oldShareId] = $record->shares()->create([
                'token_hash' => hash('sha256', Str::random(64)),
                'created_by' => $user->getKey(),
                'expires_at' => $this->requiredString($shareData, 'expires_at'),
                'acknowledged_at' => $acknowledgedAt,
                'acknowledged_hash' => $acknowledgedHash,
                'acknowledged_snapshot' => $acknowledgedSnapshot,
                'revoked_at' => now(),
                'acknowledged_name' => $this->optionalString($shareData, 'acknowledged_name'),
                'disputed_at' => $disputedAt,
                'disputed_obligation_id' => $disputedObligation?->getKey(),
                'disputed_name' => $this->optionalString($shareData, 'disputed_name'),
                'dispute_note' => $this->optionalString($shareData, 'dispute_note'),
                'recipient_party_id' => $recipientParty?->getKey(),
                'recipient_name' => $this->optionalString($shareData, 'recipient_name'),
                'recipient_email_snapshot' => $this->optionalString($shareData, 'recipient_email_snapshot'),
                'verification_resends' => is_int($shareData['verification_resends'] ?? null) ? $shareData['verification_resends'] : 0,
                'verification_window_started_at' => $this->optionalString($shareData, 'verification_window_started_at'),
                'verification_level' => $verification,
                'verified_at' => $verification === ShareVerificationLevel::Verified ? $this->optionalString($shareData, 'verified_at') : null,
                'disputed_aspect' => $aspect,
                'disputed_amount_minor' => $disputedAmount,
                'disputed_currency' => $this->optionalString($shareData, 'disputed_currency'),
                'disputed_claimed_on' => $this->optionalString($shareData, 'disputed_claimed_on'),
                'disputed_resolved_at' => $this->optionalString($shareData, 'disputed_resolved_at'),
                'dispute_resolution_note' => $this->optionalString($shareData, 'dispute_resolution_note'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $recordData
     * @param  array<string, Obligation>  $obligations
     * @param  array<string, Party>  $partyIds
     * @param  array<string, RecordShare>  $shareMap
     * @param  array<string, RecordProposal>  $proposalMap
     * @param  list<array{0: RecordProposal, 1: ProposalKind, 2: array<string, mixed>}>  $pendingSettlementTerms
     */
    private function restoreRecordProposals(Record $record, array $recordData, User $user, array $obligations, array $partyIds, array $shareMap, array &$proposalMap, array &$pendingSettlementTerms): void
    {
        $created = [];
        foreach ($this->listOfArrays($recordData['proposals'] ?? null) as $proposalData) {
            $oldId = $this->requiredUuid($proposalData, 'id');
            if (isset($proposalMap[$oldId])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $obligation = $obligations[$this->requiredUuid($proposalData, 'obligation_id')] ?? null;
            $kind = ProposalKind::tryFrom($this->requiredString($proposalData, 'kind'));
            $status = ProposalStatus::tryFrom($this->requiredString($proposalData, 'status'));
            $origin = ProposalOrigin::tryFrom($this->requiredString($proposalData, 'origin'));
            $terms = $proposalData['terms'] ?? null;
            $version = $this->requiredInt($proposalData, 'version');
            if ($obligation === null || $obligation->record_id !== $record->getKey() || $kind === null || $status === null || $origin === null || ! is_array($terms) || $version < 1) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }

            $recipientRaw = $proposalData['recipient_party_id'] ?? null;
            $recipientParty = null;
            if ($recipientRaw !== null) {
                if (! is_string($recipientRaw) || ! Str::isUuid($recipientRaw)) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
                $recipientParty = $partyIds[$recipientRaw] ?? null;
                if ($recipientParty === null) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
            }

            $originatorShareId = null;
            $originatorUserId = null;
            if ($origin === ProposalOrigin::Guest) {
                $oldShareId = $this->optionalString($proposalData, 'originator_share_id');
                $originatorShare = $oldShareId !== null ? ($shareMap[$oldShareId] ?? null) : null;
                if ($originatorShare === null) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
                $originatorShareId = $originatorShare->getKey();
            } else {
                $originatorUserId = $user->getKey();
            }

            $proposal = $record->proposals()->create([
                'obligation_id' => $obligation->getKey(),
                'origin' => $origin,
                'originator_user_id' => $originatorUserId,
                'originator_share_id' => $originatorShareId,
                'originator_name' => $this->requiredString($proposalData, 'originator_name'),
                'recipient_party_id' => $recipientParty?->getKey(),
                'kind' => $kind,
                'status' => $status,
                'terms' => $terms,
                'terms_hash' => $this->proposalLifecycle->termsHash($obligation, $kind, $terms),
                'rationale' => $this->optionalString($proposalData, 'rationale'),
                'version' => $version,
                'supersedes_id' => null,
                'expires_at' => $this->requiredString($proposalData, 'expires_at'),
                'responded_name' => $this->optionalString($proposalData, 'responded_name'),
                'responded_at' => $this->optionalString($proposalData, 'responded_at'),
                'applied_at' => $this->optionalString($proposalData, 'applied_at'),
            ]);
            $this->restoreProposalConsents($proposal, $proposalData, $user, $partyIds, $shareMap);
            /** @var array<string, mixed> $settlementTerms */
            $settlementTerms = $terms;
            $pendingSettlementTerms[] = [$proposal, $kind, $settlementTerms];
            $created[$oldId] = [$proposal, $proposalData['supersedes_id'] ?? null];
            $proposalMap[$oldId] = $proposal;
        }

        foreach ($created as [$proposal, $supersedesRaw]) {
            if ($supersedesRaw === null) {
                continue;
            }
            if (! is_string($supersedesRaw) || ! Str::isUuid($supersedesRaw) || ! isset($proposalMap[$supersedesRaw])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $proposal->forceFill(['supersedes_id' => $proposalMap[$supersedesRaw]->getKey()])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $terms
     * @param  array<string, Obligation>  $obligations
     * @return array<string, mixed>
     */
    private function remapSettlementTerms(array $terms, array $obligations): array
    {
        $from = $obligations[$terms['from_obligation_id'] ?? ''] ?? null;
        $to = $obligations[$terms['to_obligation_id'] ?? ''] ?? null;
        if (! $from instanceof Obligation || ! $to instanceof Obligation) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        $terms['from_obligation_id'] = (string) $from->getKey();
        $terms['to_obligation_id'] = (string) $to->getKey();

        return $terms;
    }

    /**
     * @param  array<string, mixed>  $terms
     * @param  array<string, Obligation>  $obligations
     * @return array<string, mixed>
     */
    private function remapAlternateSettlementTerms(array $terms, array $obligations): array
    {
        foreach (['other_obligation_id', 'payable_obligation_id', 'receivable_obligation_id'] as $key) {
            $raw = $terms[$key] ?? null;
            if ($raw === null) {
                continue;
            }
            $mapped = is_string($raw) ? ($obligations[$raw] ?? null) : null;
            if (! $mapped instanceof Obligation) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            $terms[$key] = (string) $mapped->getKey();
        }

        return $terms;
    }

    /**
     * @param  array<string, mixed>  $proposalData
     * @param  array<string, Party>  $partyIds
     * @param  array<string, RecordShare>  $shareMap
     */
    private function restoreProposalConsents(RecordProposal $proposal, array $proposalData, User $user, array $partyIds, array $shareMap): void
    {
        foreach ($this->listOfArrays($proposalData['consents'] ?? null) as $consentData) {
            $level = ProposalConsentLevel::tryFrom($this->requiredString($consentData, 'level'));
            if ($level === null) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }

            $partyRaw = $consentData['party_id'] ?? null;
            $party = null;
            if ($partyRaw !== null) {
                if (! is_string($partyRaw) || ! Str::isUuid($partyRaw)) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
                $party = $partyIds[$partyRaw] ?? null;
                if ($party === null) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
            }

            $shareRaw = $consentData['origin_share_id'] ?? null;
            $share = null;
            if ($shareRaw !== null) {
                if (! is_string($shareRaw) || ! Str::isUuid($shareRaw)) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
                $share = $shareMap[$shareRaw] ?? null;
                if ($share === null) {
                    throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                }
            }

            $proposal->consents()->create([
                'party_id' => $party?->getKey(),
                'name' => $this->requiredString($consentData, 'name'),
                'level' => $level,
                'channel_note' => $this->optionalString($consentData, 'channel_note'),
                'consented_at' => $this->requiredString($consentData, 'consented_at'),
                'recorded_by_user_id' => $share === null ? $user->getKey() : null,
                'origin_share_id' => $share?->getKey(),
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $maps
     * @param  list<string>  $writtenPaths
     */
    private function restoreAttachments(FinancialProfile $profile, User $user, string $sourceProfileId, array $attachments, array $maps, ZipArchive $archive, ProfileArchiveLimits $budget, array &$writtenPaths): void
    {
        $parents = [$this->morphKey((new FinancialProfile)->getMorphClass(), $sourceProfileId) => $profile];
        foreach (['records', 'obligations', 'movements', 'returns'] as $type) {
            foreach ($maps[$type] as $oldId => $model) {
                $parents[$this->morphKey($model->getMorphClass(), (string) $oldId)] = $model;
            }
        }
        $validated = [];
        foreach ($attachments as $attachmentData) {
            $parent = $parents[$this->morphKey(
                $this->requiredString($attachmentData, 'parent_type'),
                $this->requiredUuid($attachmentData, 'parent_id'),
            )] ?? null;
            $category = AttachmentCategory::tryFrom($this->requiredString($attachmentData, 'category'));
            $provenanceRaw = $this->optionalString($attachmentData, 'provenance');
            $provenance = $provenanceRaw === null ? EvidenceProvenance::SupportingDocument : EvidenceProvenance::tryFrom($provenanceRaw);
            if (! $parent instanceof Model || $category === null || $provenance === null) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }

            $validated[] = [
                'parent' => $parent,
                'category' => $category,
                'provenance' => $provenance,
                'content_hash' => $this->optionalString($attachmentData, 'content_hash'),
                'is_shared' => ($attachmentData['is_shared'] ?? false) === true,
                'quarantine_status' => QuarantineStatus::tryFrom($this->optionalString($attachmentData, 'quarantine_status') ?? 'cleared') ?? throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]),
                'id' => $this->requiredUuid($attachmentData, 'id'),
                'name' => basename($this->requiredString($attachmentData, 'original_name')),
                'link' => $this->optionalString($attachmentData, 'link_url'),
                'mime' => $this->optionalString($attachmentData, 'mime'),
                'created_at' => $this->optionalString($attachmentData, 'created_at') ?? now(),
            ];
        }

        $disk = Storage::disk('private');
        foreach ($validated as $attachment) {
            $diskPath = null;
            $size = null;
            $contentHash = $attachment['content_hash'];
            if ($attachment['link'] === null) {
                $entryName = 'files/'.$attachment['id'].'/'.$attachment['name'];
                [$buffer, $size] = $this->verifiedAttachment($archive, $entryName, $budget);
                try {
                    $contents = stream_get_contents($buffer);
                    $contentHash = hash('sha256', $contents === false ? '' : $contents);
                    if ($attachment['content_hash'] !== null && ! hash_equals($contentHash, $attachment['content_hash'])) {
                        throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
                    }
                    rewind($buffer);
                    $directory = 'attachments/'.$profile->getKey().'/'.Str::uuid();
                    $extension = strtolower(preg_replace('/[^A-Za-z0-9]+/', '', pathinfo($entryName, PATHINFO_EXTENSION)) ?? '');
                    $filename = Str::uuid().'-'.Str::slug(pathinfo($entryName, PATHINFO_FILENAME)).($extension === '' ? '' : '.'.$extension);
                    $diskPath = $directory.'/'.$filename;
                    $writtenPaths[] = $diskPath;
                    $this->prepareUpload->handle($diskPath);
                    if (! $disk->put($diskPath, $buffer)) {
                        throw ValidationException::withMessages(['file' => __('promises.restore_file_store_failed')]);
                    }
                } finally {
                    fclose($buffer);
                }
            }

            Attachment::query()->create([
                'profile_id' => $profile->getKey(),
                'attachable_type' => $attachment['parent']->getMorphClass(),
                'attachable_id' => $attachment['parent']->getKey(),
                'disk_path' => $diskPath,
                'link_url' => $attachment['link'],
                'original_name' => Str::limit($attachment['name'], 255, ''),
                'mime' => $attachment['mime'],
                'size_bytes' => $size,
                'category' => $attachment['category'],
                'content_hash' => $contentHash,
                'provenance' => $attachment['provenance'],
                'is_shared' => $attachment['is_shared'],
                'quarantine_status' => $attachment['quarantine_status'],
                'recorded_by' => $user->getKey(),
                'created_at' => $attachment['created_at'],
            ]);
        }
    }

    /** @return array{resource, int} */
    private function verifiedAttachment(ZipArchive $archive, string $name, ProfileArchiveLimits $budget): array
    {
        $stat = $archive->statName($name);
        $source = $archive->getStream($name);
        if (! is_resource($source)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        $buffer = fopen('php://temp', 'w+b');
        if ($buffer === false) {
            fclose($source);
            throw ValidationException::withMessages(['file' => __('promises.restore_file_store_failed')]);
        }

        try {
            $size = @stream_copy_to_stream($source, $buffer, $budget->remainingBytes() + 1);
            if ($size === false || $stat === false) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            if (! $budget->add($name, $size)) {
                throw ValidationException::withMessages(['file' => __('promises.restore_expanded_too_large')]);
            }
            if ($size !== $stat['size'] || ! feof($source)) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }

            rewind($buffer);
            $hash = hash_init('crc32b');
            hash_update_stream($hash, $buffer);
            if (hash_final($hash) !== sprintf('%08x', $stat['crc'])) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
            rewind($buffer);

            return [$buffer, $size];
        } catch (Throwable $exception) {
            fclose($buffer);
            throw $exception;
        } finally {
            fclose($source);
        }
    }

    private function restoredPeriodKey(mixed $periodKey, string $oldObligationId, string $newObligationId): ?string
    {
        if (! is_string($periodKey) || $periodKey === '') {
            return null;
        }

        if (str_starts_with($periodKey, $oldObligationId.':')) {
            return $newObligationId.substr($periodKey, strlen($oldObligationId));
        }

        return $newObligationId.':restored:'.hash('sha256', $periodKey);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function arrayValue(array $values, string $key): array
    {
        $value = $values[$key] ?? null;
        if (! is_array($value)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        return $value;
    }

    /** @return list<array<string, mixed>> */
    private function listOfArrays(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }
        foreach ($value as $entry) {
            if (! is_array($entry)) {
                throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
            }
        }

        return $value;
    }

    /** @param array<string, mixed> $values */
    private function requiredString(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        return $value;
    }

    /** @param array<string, mixed> $values */
    private function requiredUuid(array $values, string $key): string
    {
        $value = $this->requiredString($values, $key);
        if (! Str::isUuid($value) || $value !== strtolower($value)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        return $value;
    }

    /** @param array<string, mixed> $values */
    private function requiredInt(array $values, string $key): int
    {
        $value = $values[$key] ?? null;
        if (! is_int($value)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        return $value;
    }

    /** @param array<string, mixed> $values */
    private function optionalInt(array $values, string $key): ?int
    {
        $value = $values[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_int($value)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return numeric-string
     */
    private function restoreQuantity(array $values, string $key, bool $fractionable): string
    {
        try {
            return QuantityValidator::positive($this->requiredString($values, $key), 'file', $fractionable);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }
    }

    /** @param array<string, mixed> $values */
    private function optionalString(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        return $value;
    }

    /** @param array<string, mixed> $values */
    private function optionalBool(array $values, string $key, bool $default): bool
    {
        $value = $values[$key] ?? $default;
        if (! is_bool($value)) {
            throw ValidationException::withMessages(['file' => __('promises.restore_zip_invalid')]);
        }

        return $value;
    }

    private function morphKey(string $type, string $id): string
    {
        return $type.':'.$id;
    }
}

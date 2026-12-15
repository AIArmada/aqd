<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Data\GenerateInstalmentScheduleData;
use App\Features\PromiseTracker\Actions\Data\OffsetObligationsData;
use App\Features\PromiseTracker\Actions\Data\ReduceObligationData;
use App\Features\PromiseTracker\Actions\Data\SaveChargeTermsData;
use App\Features\PromiseTracker\Actions\Money\OffsetObligations;
use App\Features\PromiseTracker\Actions\Money\RegenerateInstalments;
use App\Features\PromiseTracker\Actions\Obligations\ReduceObligationBalance;
use App\Features\PromiseTracker\Actions\Obligations\SaveChargeTerms;
use App\Features\PromiseTracker\Domain\Charges\ChargeGuard;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ProposalOrigin;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Domain\Queries\ChargeAccrualHistory;
use App\Features\PromiseTracker\Domain\Queries\ChargeTermsHash;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordParty;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ProposalActivity as ProposalActivityNotification;
use App\Features\PromiseTracker\Services\RecordShareNotificationRecipients;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class ProposalLifecycle
{
    public function __construct(
        private AgreementSnapshot $agreementSnapshot,
        private ActivityLogger $activityLogger,
        private ChargeAccrualHistory $accrualHistory,
        private ChargeGuard $chargeGuard,
        private ChargeProposalInvalidator $chargeProposalInvalidator,
        private ChargeTermsHash $chargeTermsHash,
        private OffsetObligations $offsetObligations,
        private OutstandingBalance $outstandingBalance,
        private RecordShareNotificationRecipients $recipients,
        private ReduceObligationBalance $reduceBalance,
        private RegenerateInstalments $regenerateInstalments,
        private SaveChargeTerms $saveChargeTerms,
        private SettlementApplier $settlementApplier,
        private SettlementConsents $settlementConsents,
    ) {}

    public function create(
        Record $record,
        Obligation $obligation,
        ProposalOrigin $origin,
        ?User $originatorUser,
        ?RecordShare $originatorShare,
        string $originatorName,
        CreateRecordProposalData $data,
        ?RecordProposal $supersedes = null,
    ): RecordProposal {
        $this->requireTransaction();
        $obligation->loadMissing('record.profile', 'moneySubject');
        if ($record->is_archived) {
            throw ValidationException::withMessages(['proposal' => 'An archived promise cannot be negotiated.']);
        }
        if ($data->kind === ProposalKind::TriPartySettlement && $origin !== ProposalOrigin::Profile) {
            throw ValidationException::withMessages(['proposal' => 'Settlements can only be proposed by the recording profile. Guests consent to the profile offer instead.']);
        }
        $this->assertObligationNegotiable($obligation);
        $terms = $this->enrichTerms($obligation, $data->kind, $data->terms);
        $this->assertTermsValid($obligation, $data->kind, $terms);

        $recipientPartyId = $origin === ProposalOrigin::Guest
            ? $originatorShare?->recipient_party_id
            : $record->partyLinks()
                ->where('role', PartyRole::Counterparty->value)
                ->where('is_primary', true)
                ->value('party_id');

        $maxVersion = RecordProposal::query()
            ->where('obligation_id', $obligation->getKey())
            ->lockForUpdate()
            ->pluck('version')
            ->max();

        $proposal = RecordProposal::query()->create([
            'record_id' => $record->getKey(),
            'obligation_id' => $obligation->getKey(),
            'origin' => $origin,
            'originator_user_id' => $originatorUser?->getKey(),
            'originator_share_id' => $originatorShare?->getKey(),
            'originator_name' => $originatorName,
            'recipient_party_id' => $recipientPartyId !== null ? (string) $recipientPartyId : null,
            'kind' => $data->kind,
            'status' => $data->send ? ProposalStatus::Sent : ProposalStatus::Draft,
            'terms' => $terms,
            'terms_hash' => $this->termsHash($obligation, $data->kind, $terms),
            'rationale' => $data->rationale,
            'version' => (int) ($maxVersion ?? 0) + 1,
            'supersedes_id' => $supersedes?->getKey(),
            'expires_at' => $data->expiresAt,
        ]);

        $this->activityLogger->record(
            $record->profile,
            $originatorUser,
            $proposal,
            $data->send ? 'record_proposal_sent' : 'record_proposal_created',
            after: [
                'record_id' => $record->getKey(),
                'obligation_id' => $obligation->getKey(),
                'kind' => $data->kind->value,
                'status' => $proposal->status->value,
                'version' => $proposal->version,
                'terms' => $terms,
                'expires_at' => $proposal->expires_at->toIso8601String(),
            ],
        );

        return $proposal;
    }

    public function applyAccepted(RecordProposal $proposal, Obligation $obligation, User $actorUser, string $respondedName): void
    {
        $this->requireTransaction();
        $obligation->loadMissing('record.profile', 'moneySubject');
        if ($obligation->record->is_archived) {
            throw ValidationException::withMessages(['proposal' => 'An archived promise cannot be negotiated.']);
        }
        $this->assertObligationNegotiable($obligation);
        if (! hash_equals($this->termsHash($obligation, $proposal->kind, $proposal->terms), $proposal->terms_hash)) {
            throw ValidationException::withMessages(['proposal' => 'This proposal no longer matches its recorded terms.']);
        }
        $this->assertTermsValid($obligation, $proposal->kind, $proposal->terms);

        $before = [
            'status' => $obligation->status->value,
            'due_on' => $obligation->due_on?->toDateString(),
        ];

        match ($proposal->kind) {
            ProposalKind::DueDateExtension => $this->applyDueDateExtension($obligation, $proposal, $actorUser),
            ProposalKind::Pause => $obligation->forceFill([
                'status' => ObligationStatus::Paused,
                'pause_until_on' => is_string($proposal->terms['until_on'] ?? null) ? $proposal->terms['until_on'] : null,
            ])->save(),
            ProposalKind::PartialForgiveness => $this->applyForgiveness($obligation, $proposal, $actorUser),
            ProposalKind::RevisedInstalments => $this->applyInstalments($obligation, $proposal, $actorUser),
            ProposalKind::ReducedCharge => $this->applyReducedCharge($obligation, $proposal, $actorUser),
            ProposalKind::AlternateSettlement => $this->applyAlternateSettlement($obligation, $proposal, $actorUser),
            ProposalKind::TriPartySettlement => $this->applySettlement($proposal, $actorUser),
        };

        $proposal->forceFill([
            'status' => ProposalStatus::Accepted,
            'responded_name' => $respondedName,
            'responded_at' => now(),
            'applied_at' => now(),
        ])->save();

        $affectedObligationIds = [(string) $obligation->getKey()];
        foreach (['from_obligation_id', 'to_obligation_id', 'other_obligation_id', 'payable_obligation_id', 'receivable_obligation_id'] as $legKey) {
            $legId = is_string($proposal->terms[$legKey] ?? null) ? $proposal->terms[$legKey] : null;
            if ($legId !== null && ! in_array($legId, $affectedObligationIds, true)) {
                $affectedObligationIds[] = $legId;
            }
        }
        $this->resolveOpenDisputes($affectedObligationIds, $actorUser, $proposal);

        $supersededObligationIds = [$obligation->getKey()];
        if ($proposal->kind === ProposalKind::AlternateSettlement) {
            $otherId = is_string($proposal->terms['other_obligation_id'] ?? null) ? $proposal->terms['other_obligation_id'] : null;
            if ($otherId !== null) {
                $supersededObligationIds[] = $otherId;
            }
        }

        RecordProposal::query()
            ->whereIn('obligation_id', $supersededObligationIds)
            ->whereKeyNot($proposal->getKey())
            ->whereIn('status', [ProposalStatus::Draft->value, ProposalStatus::Sent->value])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(static function (RecordProposal $other): void {
                $other->forceFill(['status' => ProposalStatus::Superseded])->save();
            });

        $obligation->refresh();
        $this->activityLogger->record(
            $obligation->record->profile,
            $actorUser,
            $proposal,
            'record_proposal_accepted',
            $before,
            after: [
                'kind' => $proposal->kind->value,
                'terms' => $proposal->terms,
                'obligation_status' => $obligation->status->value,
                'due_on' => $obligation->due_on?->toDateString(),
                'pause_until_on' => $obligation->pause_until_on?->toDateString(),
            ],
        );
    }

    public function markResponded(RecordProposal $proposal, ProposalStatus $status, string $respondedName): void
    {
        $proposal->forceFill([
            'status' => $status,
            'responded_name' => $respondedName,
            'responded_at' => now(),
        ])->save();
    }

    public function expireIfStale(RecordProposal $proposal, ?User $actor = null): void
    {
        DB::transaction(function () use ($proposal, $actor): void {
            $locked = RecordProposal::query()->whereKey($proposal->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->effectiveStatus() !== ProposalStatus::Expired) {
                return;
            }
            $locked->forceFill(['status' => ProposalStatus::Expired])->save();
            $locked->record->loadMissing('profile');
            $this->activityLogger->record(
                $locked->record->profile,
                $actor,
                $locked,
                'record_proposal_expired',
                after: ['obligation_id' => $locked->obligation_id, 'kind' => $locked->kind->value],
            );
            $proposal->setAttribute('status', ProposalStatus::Expired->value);
        });
    }

    public function notifyProfile(Record $record, RecordProposal $proposal, NotificationType $type, ?User $excludeUser = null): void
    {
        $record->loadMissing('profile');
        $excludeId = $excludeUser?->getKey();
        $recipients = $this->recipients->forRecord($record, $type)
            ->when($excludeId !== null, fn ($users) => $users->reject(fn (User $user): bool => $user->getKey() === $excludeId)->values());
        if ($recipients->isEmpty()) {
            return;
        }
        Notification::send($recipients, new ProposalActivityNotification([
            'type' => $type->value,
            'profile_id' => $record->profile->getKey(),
            'record_id' => $record->getKey(),
            'proposal_id' => $proposal->getKey(),
            'obligation_id' => $proposal->obligation_id,
            'kind' => $proposal->kind->value,
            'actor_name' => $proposal->originator_name,
            'title' => $record->title,
        ]));
    }

    /**
     * Binds a proposal to the material baseline it was made against: the
     * per-obligation agreement slice (principal, currency, due dates,
     * schedules, charge terms, shares, kind/activation/recurrence) and the
     * record participants. Any material change after creation — principal
     * movement, party change, charge or schedule change — changes this hash
     * and acceptance fails closed instead of silently applying stale terms.
     * Settlement kinds bind both legs.
     *
     * @param  array<string, mixed>  $terms
     */
    public function termsHash(Obligation $obligation, ProposalKind $kind, array $terms): string
    {
        $baseline = ['obligations' => [$this->materialBaseline($obligation)]];

        $legIds = match ($kind) {
            ProposalKind::TriPartySettlement => array_filter([
                is_string($terms['from_obligation_id'] ?? null) ? $terms['from_obligation_id'] : null,
                is_string($terms['to_obligation_id'] ?? null) ? $terms['to_obligation_id'] : null,
            ]),
            ProposalKind::AlternateSettlement => array_filter([
                is_string($terms['other_obligation_id'] ?? null) ? $terms['other_obligation_id'] : null,
                is_string($terms['payable_obligation_id'] ?? null) ? $terms['payable_obligation_id'] : null,
                is_string($terms['receivable_obligation_id'] ?? null) ? $terms['receivable_obligation_id'] : null,
            ]),
            default => [],
        };

        foreach (array_unique($legIds) as $legId) {
            if ($legId === (string) $obligation->getKey()) {
                continue;
            }
            $leg = Obligation::query()->whereKey($legId)->first();
            if ($leg instanceof Obligation) {
                $baseline['obligations'][] = $this->materialBaseline($leg);
            }
        }

        return $this->agreementSnapshot->hash([
            'obligation_id' => $obligation->getKey(),
            'kind' => $kind->value,
            'terms' => $terms,
            'baseline' => $baseline,
        ]);
    }

    /** @return array<string, mixed> */
    private function materialBaseline(Obligation $obligation): array
    {
        $obligation->loadMissing('record.profile');
        $record = $obligation->record;
        $snapshot = $this->agreementSnapshot->forRecord($record);
        $slice = null;
        foreach ($snapshot['obligations'] ?? [] as $item) {
            if (is_array($item) && ($item['id'] ?? null) === (string) $obligation->getKey()) {
                $slice = $item;
                break;
            }
        }

        return [
            'record_title' => $record->title,
            'archived' => $record->is_archived,
            'participants' => array_map(static fn (array $party): array => [
                'party_id' => $party['party_id'] ?? null,
                'role' => $party['role'] ?? null,
                'is_primary' => $party['is_primary'] ?? null,
            ], is_array($snapshot['parties'] ?? null) ? $snapshot['parties'] : []),
            'obligation' => $slice,
        ];
    }

    private function assertObligationNegotiable(Obligation $obligation): void
    {
        if (! in_array($obligation->status, [ObligationStatus::Open, ObligationStatus::Paused], true)) {
            throw ValidationException::withMessages(['proposal' => 'Only an open or paused promise can be negotiated.']);
        }
    }

    /** @param array<string, mixed> $terms */
    private function assertTermsValid(Obligation $obligation, ProposalKind $kind, array $terms): void
    {
        $today = today($obligation->record->profile->timezone)->toDateString();
        match ($kind) {
            ProposalKind::DueDateExtension => $this->assertDueDate($obligation, $terms, $today),
            ProposalKind::Pause => $this->assertPause($terms, $today),
            ProposalKind::PartialForgiveness => $this->assertForgiveness($obligation, $terms),
            ProposalKind::RevisedInstalments => $this->assertInstalments($obligation, $terms),
            ProposalKind::ReducedCharge => $this->assertReducedCharge($obligation, $terms),
            ProposalKind::AlternateSettlement => $this->assertAlternateSettlement($obligation, $terms),
            ProposalKind::TriPartySettlement => $this->assertSettlement($obligation, $terms),
        };
    }

    /** @param array<string, mixed> $terms */
    private function assertDueDate(Obligation $obligation, array $terms, string $today): void
    {
        $dueOn = is_string($terms['due_on'] ?? null) ? $terms['due_on'] : null;
        if ($dueOn === null || $dueOn < $today) {
            throw ValidationException::withMessages(['dueOn' => 'Choose a new due date that is not in the past.']);
        }
        $current = $obligation->due_on?->toDateString();
        if ($current !== null && $dueOn <= $current) {
            throw ValidationException::withMessages(['dueOn' => 'Choose a due date after the current due date.']);
        }
    }

    /** @param array<string, mixed> $terms */
    private function assertPause(array $terms, string $today): void
    {
        $untilOn = $terms['until_on'] ?? null;
        if ($untilOn !== null && (! is_string($untilOn) || $untilOn <= $today)) {
            throw ValidationException::withMessages(['untilOn' => 'Choose a pause end date in the future, or leave it open-ended.']);
        }
    }

    /** @param array<string, mixed> $terms */
    private function assertForgiveness(Obligation $obligation, array $terms): void
    {
        if ($obligation->subject_type !== SubjectType::Money || $obligation->moneySubject === null) {
            throw ValidationException::withMessages(['proposal' => 'Only money promises can include forgiveness.']);
        }
        $currency = is_string($terms['currency'] ?? null) ? $terms['currency'] : null;
        $amountMinor = is_int($terms['amount_minor'] ?? null) ? $terms['amount_minor'] : null;
        if ($currency !== $obligation->moneySubject->currency || $amountMinor === null || $amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => 'The forgiveness amount must be a positive amount in the promise currency.']);
        }
        $balance = $this->outstandingBalance->forObligation($obligation)[$currency] ?? 0;
        if ($balance === 0 || $amountMinor > abs($balance)) {
            throw ValidationException::withMessages(['amount' => 'The forgiveness amount cannot exceed the current outstanding balance.']);
        }
    }

    /** @param array<string, mixed> $terms */
    private function assertInstalments(Obligation $obligation, array $terms): void
    {
        if ($obligation->subject_type !== SubjectType::Money || $obligation->moneySubject === null) {
            throw ValidationException::withMessages(['proposal' => 'Only money promises can include a revised instalment schedule.']);
        }
        if ($obligation->status !== ObligationStatus::Open) {
            throw ValidationException::withMessages(['proposal' => 'A revised instalment schedule requires an open promise.']);
        }
        GenerateInstalmentScheduleData::fromInput([
            'count' => $terms['count'] ?? null,
            'frequency' => $terms['frequency'] ?? null,
            'firstDueOn' => $terms['first_due_on'] ?? null,
            'payDayOfMonth' => $terms['pay_day'] ?? null,
        ]);
        $hasPaid = $obligation->instalments()->where('paid_minor', '>', 0)->exists()
            || $obligation->instalments()->whereHas('allocations')->exists();
        if ($hasPaid) {
            throw ValidationException::withMessages(['proposal' => 'A schedule cannot be revised after a payment has been allocated. Keep paying under the current schedule or record a correction.']);
        }
    }

    private function applyDueDateExtension(Obligation $obligation, RecordProposal $proposal, User $actorUser): void
    {
        $obligation->forceFill(['due_on' => (string) $proposal->terms['due_on']])->save();
        $this->chargeProposalInvalidator->invalidateAll($obligation, $actorUser, 'Due date changed by accepted proposal');
    }

    private function applyForgiveness(Obligation $obligation, RecordProposal $proposal, User $actorUser): void
    {
        $currency = (string) $proposal->terms['currency'];
        $amountMinor = (int) $proposal->terms['amount_minor'];
        $this->reduceBalance->handle(
            $actorUser,
            $obligation,
            ReduceObligationData::fromInput(['amount' => Money::majorString($amountMinor, $currency)], $currency),
            MoneyEntry::Forgiveness,
        );
    }

    private function applyInstalments(Obligation $obligation, RecordProposal $proposal, User $actorUser): void
    {
        $this->regenerateInstalments->handle($actorUser, $obligation, GenerateInstalmentScheduleData::fromInput([
            'count' => $proposal->terms['count'] ?? null,
            'frequency' => $proposal->terms['frequency'] ?? null,
            'firstDueOn' => $proposal->terms['first_due_on'] ?? null,
            'payDayOfMonth' => $proposal->terms['pay_day'] ?? null,
        ]));
    }

    /** @param array<string, mixed> $terms */
    private function assertSettlement(Obligation $obligation, array $terms): void
    {
        $fromId = is_string($terms['from_obligation_id'] ?? null) ? $terms['from_obligation_id'] : null;
        $toId = is_string($terms['to_obligation_id'] ?? null) ? $terms['to_obligation_id'] : null;
        $amountMinor = is_int($terms['amount_minor'] ?? null) ? $terms['amount_minor'] : null;
        $currency = is_string($terms['currency'] ?? null) ? $terms['currency'] : null;

        if ($fromId === null || $toId === null || $amountMinor === null || $currency === null) {
            throw ValidationException::withMessages(['proposal' => 'This settlement no longer matches its recorded terms.']);
        }
        if ($toId !== (string) $obligation->getKey()) {
            throw ValidationException::withMessages(['proposal' => 'A settlement is proposed on the promise it pays.']);
        }

        $from = Obligation::query()->whereKey($fromId)->first();
        $to = Obligation::query()->whereKey($toId)->first();
        if (! $from instanceof Obligation || ! $to instanceof Obligation) {
            throw ValidationException::withMessages(['proposal' => 'This settlement no longer matches its recorded terms.']);
        }

        $obligation->loadMissing('record.profile');
        $this->settlementApplier->assertLegsSettleable((string) $obligation->record->profile_id, $from, $to, $amountMinor, $currency);
    }

    private function applySettlement(RecordProposal $proposal, User $actorUser): void
    {
        $missing = $this->settlementConsents->missing($proposal);
        if ($missing !== []) {
            throw ValidationException::withMessages(['proposal' => 'This settlement is still awaiting consent from every named party.']);
        }

        $this->settlementApplier->apply($actorUser, $proposal);
    }

    /**
     * @param  array<string, mixed>  $terms
     * @return array<string, mixed>
     */
    private function enrichTerms(Obligation $obligation, ProposalKind $kind, array $terms): array
    {
        if ($kind === ProposalKind::ReducedCharge) {
            $obligation->loadMissing('chargeTerms');
            if ($obligation->chargeTerms instanceof ObligationChargeTerm && $obligation->subject_type === SubjectType::Money) {
                $obligation->loadMissing('moneySubject');
                if ($obligation->moneySubject !== null) {
                    $terms['base_terms_hash'] = $this->chargeTermsHash->forObligation($obligation);
                }
            }

            return $terms;
        }

        if ($kind === ProposalKind::AlternateSettlement) {
            $legs = $this->alternateLegs($obligation, $terms);
            $terms['payable_obligation_id'] = (string) $legs['payable']->getKey();
            $terms['receivable_obligation_id'] = (string) $legs['receivable']->getKey();
            $terms['occurred_on'] = today($obligation->record->profile->timezone)->toDateString();

            return $terms;
        }

        if ($kind === ProposalKind::TriPartySettlement) {
            $fromId = is_string($terms['from_obligation_id'] ?? null) ? $terms['from_obligation_id'] : null;
            $toId = is_string($terms['to_obligation_id'] ?? null) ? $terms['to_obligation_id'] : null;
            $from = $fromId !== null ? Obligation::query()->whereKey($fromId)->first() : null;
            $to = $toId !== null ? Obligation::query()->whereKey($toId)->first() : null;
            $fromPartyId = $from instanceof Obligation ? $this->primaryCounterpartyId($from) : null;
            $toPartyId = $to instanceof Obligation ? $this->primaryCounterpartyId($to) : null;
            if ($fromPartyId === null || $toPartyId === null) {
                throw ValidationException::withMessages(['proposal' => 'A settlement needs a named party on each promise before it can be proposed.']);
            }
            $terms['required_from_party_id'] = $fromPartyId;
            $terms['required_to_party_id'] = $toPartyId;

            return $terms;
        }

        return $terms;
    }

    /** @param array<string, mixed> $terms */
    private function assertReducedCharge(Obligation $obligation, array $terms): void
    {
        $moneySubject = $obligation->moneySubject;
        if ($obligation->subject_type !== SubjectType::Money || $moneySubject === null || $obligation->kind === ObligationKind::Recurring || ! $obligation->isActive()) {
            throw ValidationException::withMessages(['proposal' => 'Reduced charge terms require an active money promise.']);
        }
        $obligation->loadMissing('chargeTerms');
        $current = $obligation->chargeTerms;
        if (! $current instanceof ObligationChargeTerm) {
            throw ValidationException::withMessages(['proposal' => 'There are no charge terms to reduce on this promise.']);
        }

        $currency = is_string($terms['currency'] ?? null) ? $terms['currency'] : null;
        if ($currency !== $moneySubject->currency) {
            throw ValidationException::withMessages(['currency' => 'Reduced charge terms must use the promise currency.']);
        }

        $baseHash = is_string($terms['base_terms_hash'] ?? null) ? $terms['base_terms_hash'] : null;
        if ($baseHash === null || ! hash_equals($this->chargeTermsHash->forObligation($obligation), $baseHash)) {
            throw ValidationException::withMessages(['proposal' => 'The charge terms have changed since this proposal was made. Review the current terms and propose again.']);
        }

        $proposedMode = is_string($terms['mode'] ?? null) ? $terms['mode'] : null;
        $proposedKind = is_string($terms['kind'] ?? null) ? $terms['kind'] : null;
        $proposedBasis = is_string($terms['basis'] ?? null) ? $terms['basis'] : null;
        $proposedPeriod = is_string($terms['period'] ?? null) ? $terms['period'] : null;
        $proposedPenaltyKind = is_string($terms['penalty_kind'] ?? null) ? $terms['penalty_kind'] : null;
        $proposedFixedUpfront = ($terms['fixed_total_agreed_upfront'] ?? false) === true;
        if ($proposedMode === null || $proposedKind === null || $proposedPenaltyKind === null) {
            throw ValidationException::withMessages(['proposal' => 'This proposal no longer matches its recorded terms.']);
        }

        $this->chargeGuard->assertTermsAllowed(
            $obligation->record->profile,
            $proposedKind,
            $proposedBasis,
            $proposedPenaltyKind,
            $proposedFixedUpfront,
        );
        $this->assertChargeFrontier($obligation, $current, $proposedBasis, $currency);

        $principalMinor = (int) $this->chargeTermsHash->canonical($obligation)['principal_minor'];
        $this->assertReducedChargeCompleteness($terms, $proposedMode, $principalMinor);
        $this->assertChargeBurdenReduced($current, $terms);
    }

    private function assertChargeFrontier(Obligation $obligation, ObligationChargeTerm $current, ?string $proposedBasis, string $currency): void
    {
        if ($proposedBasis === 'fixed_total') {
            if ($this->accrualHistory->confirmedThrough($obligation, $currency) !== null) {
                throw ValidationException::withMessages(['proposal' => 'Accrued charges are already confirmed and cannot be replaced with fixed total terms.']);
            }

            return;
        }

        if (! in_array($proposedBasis, ['flat', 'reducing_simple'], true)) {
            return;
        }

        $fixedTotalPosted = $current->fixed_total_posted_at !== null
            || MoneyMovement::query()
                ->where('obligation_id', $obligation->getKey())
                ->where('currency', $currency)
                ->where('status', MovementStatus::Confirmed->value)
                ->where('entry', MoneyEntry::ProfitCharge->value)
                ->whereJsonContains('calculation', ['fixed_total' => true])
                ->exists();
        if ($fixedTotalPosted) {
            throw ValidationException::withMessages(['proposal' => 'The fixed total is already posted and cannot be replaced with accrual terms.']);
        }
    }

    /** @param array<string, mixed> $terms */
    private function assertReducedChargeCompleteness(array $terms, string $proposedMode, int $principalMinor): void
    {
        if (! in_array($proposedMode, ['auto_propose', 'auto_apply'], true)) {
            return;
        }

        $kind = is_string($terms['kind'] ?? null) ? $terms['kind'] : null;
        $basis = is_string($terms['basis'] ?? null) ? $terms['basis'] : null;
        $period = is_string($terms['period'] ?? null) ? $terms['period'] : null;
        if ($kind === 'none' || $basis === null || $period === null) {
            throw ValidationException::withMessages(['proposal' => 'Automatic charges need a kind, basis, and period.']);
        }

        if ($basis === 'fixed_total') {
            $total = is_int($terms['total_payable_minor'] ?? null) ? $terms['total_payable_minor'] : null;
            if ($kind !== 'profit' || $total === null) {
                throw ValidationException::withMessages(['proposal' => 'Fixed total terms need profit and a total payable amount.']);
            }
            if ($total <= $principalMinor) {
                throw ValidationException::withMessages(['proposal' => 'Total payable must be greater than the original principal.']);
            }
            $cap = is_int($terms['cap_minor'] ?? null) ? $terms['cap_minor'] : null;
            if ($cap !== null && $total - $principalMinor > $cap) {
                throw ValidationException::withMessages(['proposal' => 'The fixed total charges exceed the proposed lifetime cap.']);
            }
        } else {
            $rate = is_string($terms['rate'] ?? null) ? $terms['rate'] : null;
            if ($rate === null || ! is_numeric($rate) || bccomp($rate, '0', 8) <= 0) {
                throw ValidationException::withMessages(['proposal' => 'Automatic accrual needs a rate greater than zero.']);
            }
        }

        $penaltyKind = is_string($terms['penalty_kind'] ?? null) ? $terms['penalty_kind'] : null;
        $penaltyValue = is_int($terms['penalty_value'] ?? null) ? $terms['penalty_value'] : null;
        if ($penaltyKind !== null && $penaltyKind !== 'none' && $penaltyValue === null) {
            throw ValidationException::withMessages(['proposal' => 'Automatic penalties need a value.']);
        }
    }

    /** @param array<string, mixed> $terms */
    private function assertChargeBurdenReduced(ObligationChargeTerm $current, array $terms): void
    {
        $modeRank = ['none' => 0, 'manual' => 1, 'auto_propose' => 2, 'auto_apply' => 3];
        $proposedMode = (string) $terms['mode'];
        $proposedKind = (string) $terms['kind'];
        $proposedRate = is_string($terms['rate'] ?? null) ? $terms['rate'] : null;
        $proposedBasis = is_string($terms['basis'] ?? null) ? $terms['basis'] : null;
        $proposedPeriod = is_string($terms['period'] ?? null) ? $terms['period'] : null;
        $proposedGrace = is_int($terms['grace_days'] ?? null) ? $terms['grace_days'] : null;
        $proposedCap = is_int($terms['cap_minor'] ?? null) ? $terms['cap_minor'] : null;
        $proposedTotal = is_int($terms['total_payable_minor'] ?? null) ? $terms['total_payable_minor'] : null;
        $proposedPenaltyKind = (string) $terms['penalty_kind'];
        $proposedPenaltyValue = is_int($terms['penalty_value'] ?? null) ? $terms['penalty_value'] : null;
        $proposedAllocation = is_string($terms['allocation_order'] ?? null) ? $terms['allocation_order'] : null;
        $proposedFormal = ($terms['is_formal'] ?? false) === true;

        $currentRate = $current->rate === null ? null : (string) $current->rate;
        if (($proposedRate !== null && ! is_numeric($proposedRate)) || ($currentRate !== null && ! is_numeric($currentRate))) {
            throw ValidationException::withMessages(['proposal' => 'A reduced-charge proposal must not increase any part of the current charges.']);
        }
        $identical = $proposedMode === $current->mode
            && $proposedKind === $current->kind
            && (($proposedRate === null && $currentRate === null) || ($proposedRate !== null && $currentRate !== null && bccomp($proposedRate, $currentRate, 8) === 0))
            && $proposedBasis === $current->basis
            && $proposedPeriod === $current->period
            && $proposedGrace === $current->grace_days
            && $proposedCap === $current->cap_minor
            && $proposedTotal === $current->total_payable_minor
            && $proposedPenaltyKind === $current->penalty_kind
            && $proposedPenaltyValue === $current->penalty_value
            && $proposedAllocation === $current->allocation_order
            && $proposedFormal === $current->is_formal;
        if ($identical) {
            throw ValidationException::withMessages(['proposal' => 'These are already the current charge terms. Propose a genuine reduction.']);
        }

        $reject = static fn (): ValidationException => ValidationException::withMessages(['proposal' => 'A reduced-charge proposal must not increase any part of the current charges.']);

        if (($modeRank[$proposedMode] ?? 99) > ($modeRank[$current->mode] ?? 99)) {
            throw $reject();
        }
        if ($proposedGrace !== null && $proposedGrace < $current->grace_days) {
            throw $reject();
        }
        if ($current->cap_minor !== null && ($proposedCap === null || $proposedCap > $current->cap_minor)) {
            throw $reject();
        }
        if ($current->is_formal && ! $proposedFormal) {
            throw $reject();
        }

        if ($proposedKind !== 'none') {
            if ($current->kind === 'none') {
                throw $reject();
            }
            if ($proposedBasis !== $current->basis || $proposedPeriod !== $current->period || $proposedAllocation !== $current->allocation_order) {
                throw $reject();
            }
            if ($proposedBasis === 'fixed_total') {
                if ($proposedTotal === null || $current->total_payable_minor === null || $proposedTotal >= $current->total_payable_minor) {
                    throw $reject();
                }
            } else {
                if ($proposedRate === null || $currentRate === null || bccomp($proposedRate, $currentRate, 8) > 0) {
                    throw $reject();
                }
            }
        }

        if ($proposedPenaltyKind !== $current->penalty_kind) {
            if ($proposedPenaltyKind !== 'none' && $current->penalty_kind !== 'none') {
                throw $reject();
            }
        } elseif ($proposedPenaltyKind !== 'none' && $proposedPenaltyValue !== null && $current->penalty_value !== null && $proposedPenaltyValue > $current->penalty_value) {
            throw $reject();
        }
    }

    private function applyReducedCharge(Obligation $obligation, RecordProposal $proposal, User $actorUser): void
    {
        $terms = $proposal->terms;
        $currency = (string) $terms['currency'];
        $penaltyKind = (string) $terms['penalty_kind'];
        $penaltyValue = is_int($terms['penalty_value'] ?? null) ? $terms['penalty_value'] : null;

        $this->saveChargeTerms->handle($actorUser, $obligation, SaveChargeTermsData::fromInput([
            'currency' => $currency,
            'mode' => $terms['mode'],
            'kind' => $terms['kind'],
            'rate' => $terms['rate'] ?? null,
            'basis' => $terms['basis'] ?? null,
            'period' => $terms['period'] ?? null,
            'graceDays' => $terms['grace_days'],
            'cap' => is_int($terms['cap_minor'] ?? null) ? Money::majorString($terms['cap_minor'], $currency) : null,
            'totalPayable' => is_int($terms['total_payable_minor'] ?? null) ? Money::majorString($terms['total_payable_minor'], $currency) : null,
            'penaltyKind' => $penaltyKind,
            'penaltyValue' => $penaltyValue === null ? null : ($penaltyKind === 'fixed' ? Money::majorString($penaltyValue, $currency) : (string) $penaltyValue),
            'allocationOrder' => $terms['allocation_order'],
            'isFormal' => $terms['is_formal'] ?? false,
            'fixedTotalAgreedUpfront' => $terms['fixed_total_agreed_upfront'] ?? false,
        ]));
    }

    /** @param array<string, mixed> $terms */
    private function assertAlternateSettlement(Obligation $obligation, array $terms): void
    {
        $legs = $this->alternateLegs($obligation, $terms);
        $payableId = is_string($terms['payable_obligation_id'] ?? null) ? $terms['payable_obligation_id'] : null;
        $receivableId = is_string($terms['receivable_obligation_id'] ?? null) ? $terms['receivable_obligation_id'] : null;
        if ($payableId !== null && $payableId !== (string) $legs['payable']->getKey()) {
            throw ValidationException::withMessages(['proposal' => 'The balances have changed direction since this settlement was proposed.']);
        }
        if ($receivableId !== null && $receivableId !== (string) $legs['receivable']->getKey()) {
            throw ValidationException::withMessages(['proposal' => 'The balances have changed direction since this settlement was proposed.']);
        }
    }

    /**
     * @param  array<string, mixed>  $terms
     * @return array{payable: Obligation, receivable: Obligation, amount_minor: int, currency: string}
     */
    private function alternateLegs(Obligation $obligation, array $terms): array
    {
        $otherId = is_string($terms['other_obligation_id'] ?? null) ? $terms['other_obligation_id'] : null;
        $amountMinor = is_int($terms['amount_minor'] ?? null) ? $terms['amount_minor'] : null;
        $currency = is_string($terms['currency'] ?? null) ? $terms['currency'] : null;
        if ($otherId === null || $otherId === (string) $obligation->getKey() || $amountMinor === null || $amountMinor <= 0 || $currency === null) {
            throw ValidationException::withMessages(['proposal' => 'This settlement no longer matches its recorded terms.']);
        }

        $other = Obligation::query()->whereKey($otherId)->first();
        if (! $other instanceof Obligation) {
            throw ValidationException::withMessages(['proposal' => 'This settlement no longer matches its recorded terms.']);
        }

        $obligation->loadMissing('record.profile', 'moneySubject');
        $other->loadMissing('record.profile', 'moneySubject');
        $profileId = (string) $obligation->record->profile_id;
        foreach ([$obligation, $other] as $leg) {
            if ((string) $leg->record->profile_id !== $profileId
                || $leg->record->is_archived
                || $leg->subject_type !== SubjectType::Money
                || $leg->moneySubject?->currency !== $currency
                || $leg->status !== ObligationStatus::Open
                || $leg->kind === ObligationKind::Recurring
                || ! $leg->isActive()
                || $leg->shares()->exists()) {
                throw ValidationException::withMessages(['proposal' => 'Alternate settlements require open, active, unsplit money promises in the same profile and currency.']);
            }
        }

        $partyId = $this->primaryCounterpartyId($obligation);
        if ($partyId === null || $partyId !== $this->primaryCounterpartyId($other)) {
            throw ValidationException::withMessages(['proposal' => 'Alternate settlements must be between promises with the same party.']);
        }

        $directionByObligation = [];
        foreach ([$obligation, $other] as $leg) {
            $balance = $this->outstandingBalance->forObligation($leg)[$currency] ?? 0;
            if ($balance === 0) {
                throw ValidationException::withMessages(['proposal' => 'Alternate settlements require outstanding balances on both promises.']);
            }
            $directionByObligation[(string) $leg->getKey()] = $leg->direction->forBalance($balance);
            if ($amountMinor > abs($balance)) {
                throw ValidationException::withMessages(['proposal' => 'The settlement amount cannot exceed either outstanding balance.']);
            }
        }

        $payable = $directionByObligation[(string) $obligation->getKey()] === Direction::Payable ? $obligation : $other;
        $receivable = $payable->getKey() === $obligation->getKey() ? $other : $obligation;
        if ($directionByObligation[(string) $receivable->getKey()] !== Direction::Receivable) {
            throw ValidationException::withMessages(['proposal' => 'Alternate settlements require opposite balance directions.']);
        }

        return ['payable' => $payable, 'receivable' => $receivable, 'amount_minor' => $amountMinor, 'currency' => $currency];
    }

    private function primaryCounterpartyId(Obligation $obligation): ?string
    {
        $id = RecordParty::query()
            ->where('record_id', $obligation->record_id)
            ->where('role', PartyRole::Counterparty->value)
            ->where('is_primary', true)
            ->value('party_id');

        return $id === null ? null : (string) $id;
    }

    private function applyAlternateSettlement(Obligation $obligation, RecordProposal $proposal, User $actorUser): void
    {
        $legs = $this->alternateLegs($obligation, $proposal->terms);
        $occurredOn = is_string($proposal->terms['occurred_on'] ?? null)
            ? $proposal->terms['occurred_on']
            : today($obligation->record->profile->timezone)->toDateString();

        $this->offsetObligations->handle($actorUser, OffsetObligationsData::fromInput([
            'payableObligationId' => (string) $legs['payable']->getKey(),
            'receivableObligationId' => (string) $legs['receivable']->getKey(),
            'amount' => Money::majorString($legs['amount_minor'], $legs['currency']),
            'currency' => $legs['currency'],
            'occurredOn' => $occurredOn,
            'agreementAttested' => true,
        ])->withAgreementProposal((string) $proposal->getKey()));
    }

    public function assertGuestRecipient(RecordShare $share, string $name): void
    {
        $share->assertRecipientName($name);
    }

    /**
     * An accepted proposal changes the material terms a dispute was raised
     * against, so open share disputes on the affected promises are resolved
     * with a pointer to the accepted proposal instead of being stranded.
     *
     * @param  list<string>  $obligationIds
     */
    private function resolveOpenDisputes(array $obligationIds, User $actorUser, RecordProposal $proposal): void
    {
        $shares = RecordShare::query()
            ->whereIn('disputed_obligation_id', $obligationIds)
            ->whereNotNull('disputed_at')
            ->whereNull('disputed_resolved_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($shares as $share) {
            $share->forceFill([
                'disputed_resolved_at' => now(),
                'disputed_resolved_by' => $actorUser->getKey(),
                'dispute_resolution_note' => 'Resolved by accepted proposal '.$proposal->version.' ('.$proposal->kind->value.').',
            ])->save();
            $share->loadMissing('record.profile');
            $this->activityLogger->record(
                $share->record->profile,
                $actorUser,
                $share,
                'record_share_dispute_resolved',
                after: [
                    'record_id' => $share->record_id,
                    'share_id' => $share->getKey(),
                    'disputed_obligation_id' => $share->disputed_obligation_id,
                    'resolution_note' => 'Resolved by accepted proposal '.$proposal->version.' ('.$proposal->kind->value.').',
                ],
            );
        }
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Proposal writes require an owning action transaction.');
        }
    }
}

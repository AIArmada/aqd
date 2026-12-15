<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Data\GenerateInstalmentScheduleData;
use App\Features\PromiseTracker\Actions\Data\ReduceObligationData;
use App\Features\PromiseTracker\Actions\Money\RegenerateInstalments;
use App\Features\PromiseTracker\Actions\Obligations\ReduceObligationBalance;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\ProposalKind;
use App\Features\PromiseTracker\Domain\Enums\ProposalOrigin;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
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
        private ChargeProposalInvalidator $chargeProposalInvalidator,
        private OutstandingBalance $outstandingBalance,
        private RecordShareNotificationRecipients $recipients,
        private ReduceObligationBalance $reduceBalance,
        private RegenerateInstalments $regenerateInstalments,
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
        $this->assertTermsValid($obligation, $data->kind, $data->terms);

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
            'terms' => $data->terms,
            'terms_hash' => $this->termsHash($obligation, $data->kind, $data->terms),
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
                'terms' => $data->terms,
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
            ProposalKind::Pause => $obligation->forceFill(['status' => ObligationStatus::Paused])->save(),
            ProposalKind::PartialForgiveness => $this->applyForgiveness($obligation, $proposal, $actorUser),
            ProposalKind::RevisedInstalments => $this->applyInstalments($obligation, $proposal, $actorUser),
            ProposalKind::TriPartySettlement => $this->applySettlement($proposal, $actorUser),
        };

        $proposal->forceFill([
            'status' => ProposalStatus::Accepted,
            'responded_name' => $respondedName,
            'responded_at' => now(),
            'applied_at' => now(),
        ])->save();

        RecordProposal::query()
            ->where('obligation_id', $obligation->getKey())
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

    /** @param array<string, mixed> $terms */
    public function termsHash(Obligation $obligation, ProposalKind $kind, array $terms): string
    {
        return $this->agreementSnapshot->hash([
            'obligation_id' => $obligation->getKey(),
            'kind' => $kind->value,
            'terms' => $terms,
        ]);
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

    public function assertGuestRecipient(RecordShare $share, string $name): void
    {
        $share->assertRecipientName($name);
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Proposal writes require an owning action transaction.');
        }
    }
}

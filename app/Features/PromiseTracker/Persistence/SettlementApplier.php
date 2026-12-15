<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Atomic tri-party settlement applier.
 *
 * Settles a receivable leg and a payable leg in one transaction once every
 * party has consented: a confirmed collection on what the first party owes
 * the profile, a confirmed payment on what the profile owes the second
 * party, cross-linked as one settlement group. Either both legs post or
 * neither does; balances are re-validated under lock.
 */
final readonly class SettlementApplier
{
    public function __construct(
        private ConfirmedMovementWriter $writer,
        private OutstandingBalance $outstandingBalance,
        private ActivityLogger $activityLogger,
        private RecordWriteLock $writeLock,
    ) {}

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Settlement application requires a database transaction.');
        }
    }

    /** @return array{collection: MoneyMovement, payment: MoneyMovement} */
    public function apply(User $actor, RecordProposal $proposal): array
    {
        $this->requireTransaction();
        $terms = $proposal->terms;
        $fromId = (string) ($terms['from_obligation_id'] ?? '');
        $toId = (string) ($terms['to_obligation_id'] ?? '');
        $amountMinor = (int) ($terms['amount_minor'] ?? 0);
        $currency = (string) ($terms['currency'] ?? '');

        $recordIds = Obligation::query()->whereIn('id', [$fromId, $toId])->pluck('record_id')->map(static fn (mixed $id): string => (string) $id)->unique()->values()->all();
        $this->writeLock->records(array_values($recordIds));
        $locked = Obligation::query()
            ->whereIn('id', [$fromId, $toId])
            ->orderBy('id')
            ->lockForUpdate()
            ->with(['record.profile', 'moneySubject'])
            ->get()
            ->keyBy(static fn (Obligation $obligation): string => (string) $obligation->getKey());
        $from = $locked->get($fromId);
        $to = $locked->get($toId);

        if (! $from instanceof Obligation || ! $to instanceof Obligation) {
            throw ValidationException::withMessages(['proposal' => 'This settlement no longer matches its recorded terms.']);
        }

        Gate::forUser($actor)->authorize('recordMovement', $from);
        Gate::forUser($actor)->authorize('recordMovement', $to);
        $proposal->loadMissing('record.profile');
        $this->assertLegsSettleable((string) $proposal->record->profile_id, $from, $to, $amountMinor, $currency);

        $today = today($from->record->profile->timezone)->toDateString();
        $collection = $this->writer->handle($actor, $from, RecordMovementData::confirmed(
            $amountMinor,
            $currency,
            MoneyEntry::settlementFor($from->direction, $this->outstandingBalance->forObligation($from)[$currency] ?? 0),
            $today,
            'Tri-party settlement with '.$to->record->title.'.',
            ['settlement_proposal_id' => (string) $proposal->getKey(), 'settlement_role' => 'from_collection'],
        ));
        $payment = $this->writer->handle($actor, $to, RecordMovementData::confirmed(
            $amountMinor,
            $currency,
            MoneyEntry::settlementFor($to->direction, $this->outstandingBalance->forObligation($to)[$currency] ?? 0),
            $today,
            'Tri-party settlement with '.$from->record->title.'.',
            ['settlement_proposal_id' => (string) $proposal->getKey(), 'settlement_role' => 'to_payment'],
        ));
        $collection->forceFill(['linked_movement_id' => $payment->getKey()])->save();
        $payment->forceFill(['linked_movement_id' => $collection->getKey()])->save();

        $proposal->loadMissing('record.profile');
        $this->activityLogger->record(
            $proposal->record->profile,
            $actor,
            $proposal,
            'settlement_applied',
            after: [
                'proposal_id' => (string) $proposal->getKey(),
                'collection_id' => (string) $collection->getKey(),
                'payment_id' => (string) $payment->getKey(),
                'amount_minor' => $amountMinor,
                'currency' => $currency,
            ],
        );

        return ['collection' => $collection, 'payment' => $payment];
    }

    public function assertLegsSettleable(string $profileId, Obligation $from, Obligation $to, int $amountMinor, string $currency): void
    {
        foreach ([$from, $to] as $leg) {
            $leg->loadMissing('record.profile', 'moneySubject');
            if ((string) $leg->record->profile_id !== $profileId
                || $leg->record->is_archived
                || $leg->subject_type !== SubjectType::Money
                || $leg->moneySubject?->currency !== $currency
                || $leg->status !== ObligationStatus::Open
                || $leg->kind === ObligationKind::Recurring
                || ! $leg->isActive()
                || $leg->shares()->exists()) {
                throw ValidationException::withMessages(['proposal' => 'Settlements require open, active, unsplit money promises in the same profile and currency.']);
            }
        }

        $fromBalance = $this->outstandingBalance->forObligation($from)[$currency] ?? 0;
        $toBalance = $this->outstandingBalance->forObligation($to)[$currency] ?? 0;
        if ($amountMinor <= 0
            || $from->direction->forBalance($fromBalance) !== Direction::Receivable
            || $to->direction->forBalance($toBalance) !== Direction::Payable
            || $amountMinor > abs($fromBalance)
            || $amountMinor > abs($toBalance)) {
            throw ValidationException::withMessages(['proposal' => 'The settlement amount must be covered by what the first party owes and what is owed to the second party.']);
        }
    }
}

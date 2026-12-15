<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Shares;

use App\Features\PromiseTracker\Actions\Data\ReportSharePaymentData;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Domain\Queries\BankReferenceDuplicate;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Notifications\SharePaymentReported as SharePaymentReportedNotification;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use App\Features\PromiseTracker\Persistence\SubmissionKeys;
use App\Features\PromiseTracker\Services\RecordShareNotificationRecipients;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

final readonly class ReportSharePayment
{
    public function __construct(
        private readonly AgreementSnapshot $agreementSnapshot,
        private readonly ActivityLogger $activityLogger,
        private readonly OutstandingBalance $outstandingBalance,
        private readonly RecordShareNotificationRecipients $recipients,
        private readonly RecordWriteLock $writeLock,
        private readonly SubmissionKeys $submissions,
        private readonly BankReferenceDuplicate $bankReferenceDuplicate,
    ) {}

    public function handle(RecordShare $share, ReportSharePaymentData $data, ?string $submissionKey = null): MoneyMovement
    {
        return DB::transaction(function () use ($share, $data, $submissionKey): MoneyMovement {
            $record = $this->writeLock->record((string) $share->record_id);
            $record->loadMissing('profile.owner');
            $lockedShare = RecordShare::query()->active()->where('record_id', $record->getKey())->whereKey($share->getKey())->lockForUpdate()->firstOrFail();
            $lockedShare->assertRecipientName($data->name);

            $obligation = Obligation::query()
                ->where('record_id', $record->getKey())
                ->whereKey($data->obligationId)
                ->lockForUpdate()
                ->firstOrFail();
            $obligation->loadMissing('moneySubject');

            $actorUser = $record->profile->owner;

            return $this->submissions->run(
                $actorUser,
                $record->profile,
                'share.payment_report',
                $submissionKey,
                [
                    'share_id' => (string) $lockedShare->getKey(),
                    'obligation_id' => $data->obligationId,
                    'name' => $data->name,
                    'amount' => $data->amount,
                    'occurred_on' => $data->occurredOn,
                    'reference' => $data->reference,
                    'note' => $data->note,
                    'financial_hash' => $data->financialHash,
                ],
                function () use ($record, $lockedShare, $obligation, $data): MoneyMovement {
                    if ($obligation->subject_type !== SubjectType::Money || $obligation->moneySubject === null) {
                        throw ValidationException::withMessages(['obligationId' => 'Only a money promise can receive a reported payment.']);
                    }
                    if ($obligation->kind === ObligationKind::Recurring) {
                        throw ValidationException::withMessages(['obligationId' => 'A recurring schedule carries no balance. Report payments on its generated occurrences.']);
                    }
                    if (! in_array($obligation->status, [ObligationStatus::Open, ObligationStatus::Paused], true)) {
                        throw ValidationException::withMessages(['obligationId' => 'Only an open or paused promise can receive a reported payment.']);
                    }
                    if ($data->occurredOn > today($record->profile->timezone)->toDateString()) {
                        throw ValidationException::withMessages(['occurredOn' => 'A reported payment cannot be dated in the future.']);
                    }

                    $snapshot = $this->agreementSnapshot->forRecord($record);
                    $expectedHash = $this->agreementSnapshot->obligationDisputeHash($record, (string) $obligation->getKey(), $snapshot);
                    if (! hash_equals($expectedHash, $data->financialHash)) {
                        throw ValidationException::withMessages(['financialHash' => 'The displayed balance has changed. Reload this page and review it again.']);
                    }

                    $currency = $obligation->moneySubject->currency;
                    try {
                        $money = Money::parseMajor($data->amount, $currency);
                    } catch (\InvalidArgumentException $exception) {
                        throw ValidationException::withMessages(['amount' => __($exception->getMessage())]);
                    }
                    if ($money->amountMinor <= 0) {
                        throw ValidationException::withMessages(['amount' => 'Enter a positive amount.']);
                    }

                    $balance = $this->outstandingBalance->forObligation($obligation)[$currency] ?? 0;
                    if ($balance === 0) {
                        throw ValidationException::withMessages(['amount' => 'This promise is already settled in this currency.']);
                    }
                    if ($money->amountMinor > abs($balance)) {
                        throw ValidationException::withMessages(['amount' => 'The reported amount cannot exceed the outstanding balance. Ask the recording profile to adjust it if you overpaid.']);
                    }

                    if ($data->reference !== null && $this->bankReferenceDuplicate->exists(
                        (string) $record->profile_id,
                        $data->reference,
                        $money->amountMinor,
                        $currency,
                        $data->occurredOn,
                        includeProposed: true,
                    )) {
                        throw ValidationException::withMessages(['reference' => 'A payment with this reference, amount and date has already been recorded in this workspace.']);
                    }

                    $movement = $obligation->moneyMovements()->create([
                        'entry' => MoneyEntry::settlementFor($obligation->direction, $balance),
                        'amount_minor' => $money->amountMinor,
                        'currency' => $currency,
                        'occurred_on' => $data->occurredOn,
                        'status' => MovementStatus::Proposed,
                        'party_id' => $lockedShare->recipient_party_id,
                        'verification_level' => VerificationLevel::Reported,
                        'source_reference' => $data->reference,
                        'note' => $data->note,
                        'recorded_by' => $lockedShare->created_by,
                        'calculation' => [
                            'reported_by_name' => $data->name,
                            'reported_via_share_id' => $lockedShare->getKey(),
                            'share_verification_level' => $lockedShare->verification_level->value,
                        ],
                    ]);

                    $this->activityLogger->record(
                        $record->profile,
                        null,
                        $movement,
                        'share_payment_reported',
                        after: [
                            'record_id' => $record->getKey(),
                            'obligation_id' => $obligation->getKey(),
                            'movement_id' => $movement->getKey(),
                            'amount_minor' => $money->amountMinor,
                            'currency' => $currency,
                            'occurred_on' => $data->occurredOn,
                            'source_reference' => $data->reference,
                            'reported_by_name' => $data->name,
                            'verification_level' => VerificationLevel::Reported->value,
                            'share_verification_level' => $lockedShare->verification_level->value,
                        ],
                    );

                    $recipients = $this->recipients->forRecord($record, NotificationType::SharePaymentReported);
                    if ($recipients->isNotEmpty()) {
                        Notification::send($recipients, new SharePaymentReportedNotification([
                            'profile_id' => $record->profile->getKey(),
                            'record_id' => $record->getKey(),
                            'title' => $record->title,
                            'share_id' => $lockedShare->getKey(),
                            'actor_name' => $data->name,
                            'amount_minor' => $money->amountMinor,
                            'currency' => $currency,
                        ]));
                    }

                    return $movement;
                },
                fn (MoneyMovement $movement): array => ['movement_id' => (string) $movement->getKey()],
                function (array $stored) use ($record, $lockedShare, $data): MoneyMovement {
                    $freshShare = RecordShare::query()->active()->where('record_id', $record->getKey())->whereKey($lockedShare->getKey())->firstOrFail();
                    $freshShare->assertRecipientName($data->name);

                    return MoneyMovement::query()->where('obligation_id', $data->obligationId)->whereKey($stored['movement_id'])->firstOrFail();
                },
            );
        });
    }
}

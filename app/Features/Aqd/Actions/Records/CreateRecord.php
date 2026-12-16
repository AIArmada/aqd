<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Records;

use App\Features\Aqd\Actions\Data\CreateRecordData;
use App\Features\Aqd\Actions\Data\RecurrenceRuleData;
use App\Features\Aqd\Actions\Data\ResolveCounterpartyData;
use App\Features\Aqd\Actions\Parties\ResolveCounterparty;
use App\Features\Aqd\Domain\Enums\ObligationKind;
use App\Features\Aqd\Domain\Enums\ObligationStatus;
use App\Features\Aqd\Domain\Enums\PartyKind;
use App\Features\Aqd\Domain\Enums\PartyRole;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ActivityLogger;
use App\Features\Aqd\Persistence\ObligationSubjectWriter;
use App\Features\Aqd\Persistence\SubmissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class CreateRecord
{
    public function __construct(
        private readonly ResolveCounterparty $resolveCounterparty,
        private readonly ObligationSubjectWriter $subjectWriter,
        private readonly ActivityLogger $activityLogger,
        private readonly SubmissionKeys $submissions,
    ) {}

    public function handle(User $user, FinancialProfile $profile, CreateRecordData $data, ?string $submissionKey = null): Record
    {
        Gate::forUser($user)->authorize('createObligation', $profile);

        return DB::transaction(function () use ($user, $profile, $data, $submissionKey): Record {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('createObligation', $profile);

            return $this->submissions->run(
                $user,
                $profile,
                'record.create',
                $submissionKey,
                [
                    'party_name' => $data->partyName,
                    'purpose' => $data->purpose,
                    'party_id' => $data->partyId,
                    'direction' => $data->direction->value,
                    'due_on' => $data->dueOn,
                    'note' => $data->note,
                    'visibility' => $data->visibility->value,
                    'kind' => $data->kind->value,
                    'activation_note' => $data->activationNote,
                    'recurrence' => $data->recurrence === null ? null : [
                        'frequency' => $data->recurrence->frequency->value,
                        'interval_count' => $data->recurrence->intervalCount,
                        'due_adjustment' => $data->recurrence->dueAdjustment->value,
                        'occurrence_amount_minor' => $data->recurrence->occurrenceAmountMinor,
                        'currency' => $data->recurrence->currency,
                        'start_on' => $data->recurrence->startOn,
                        'end_on' => $data->recurrence->endOn,
                    ],
                    'subject' => [
                        'type' => $data->subject->type->value,
                        'amount_minor' => $data->subject->amountMinor,
                        'currency' => $data->subject->currency,
                        'quantity_name' => $data->subject->quantityName,
                        'quantity_total' => $data->subject->quantityTotal,
                        'quantity_unit' => $data->subject->quantityUnit,
                        'is_fractionable' => $data->subject->isFractionable,
                        'done_criteria' => $data->subject->doneCriteria,
                    ],
                ],
                function () use ($user, $profile, $data): Record {
                    $party = $this->resolveCounterparty->handle($profile, ResolveCounterpartyData::fromInput([
                        'name' => $data->partyName,
                        'partyId' => $data->partyId,
                        'kind' => PartyKind::Individual->value,
                    ]), $data->visibility->partyOwnerId($user->getKey()));
                    $title = $data->purpose ?? $party->display_name;
                    $record = $profile->records()->create([
                        'title' => $title,
                        'note' => $data->note,
                        'is_archived' => false,
                        'created_by' => $user->getKey(),
                        'visibility' => $data->visibility,
                    ]);
                    $record->partyLinks()->create([
                        'party_id' => $party->getKey(),
                        'role' => PartyRole::Counterparty->value,
                        'is_primary' => true,
                    ]);

                    $obligation = $record->obligations()->create([
                        'direction' => $data->direction->value,
                        'title' => $title,
                        'status' => ObligationStatus::Open,
                        'subject_type' => $data->subject->type->value,
                        'due_on' => $data->dueOn,
                        'kind' => $data->kind->value,
                        'activation_note' => $data->activationNote,
                    ]);

                    if ($data->kind === ObligationKind::Recurring && $data->recurrence instanceof RecurrenceRuleData) {
                        $obligation->moneySubject()->create(['currency' => $data->recurrence->currency]);
                        $obligation->recurrence()->create([
                            'frequency' => $data->recurrence->frequency->value,
                            'interval_count' => $data->recurrence->intervalCount,
                            'due_adjustment' => $data->recurrence->dueAdjustment->value,
                            'occurrence_amount_minor' => $data->recurrence->occurrenceAmountMinor,
                            'currency' => $data->recurrence->currency,
                            'start_on' => $data->recurrence->startOn,
                            'end_on' => $data->recurrence->endOn,
                        ]);
                    } else {
                        $this->subjectWriter->handle($user, $obligation, $data->subject, $data->note);
                    }

                    $this->activityLogger->record(
                        $profile,
                        $user,
                        $record,
                        'record_created',
                        after: [
                            'record_id' => $record->getKey(),
                            'obligation_id' => $obligation->getKey(),
                            'party_id' => $party->getKey(),
                            'direction' => $data->direction->value,
                            'subject_type' => $data->subject->type->value,
                        ],
                    );

                    return $record->load([
                        'profile',
                        'partyLinks.party',
                        'obligations.moneySubject',
                        'obligations.quantitySubject',
                        'obligations.commitmentSubject',
                        'obligations.moneyMovements',
                        'obligations.recurrence',
                    ]);
                },
                fn (Record $record): array => ['record_id' => (string) $record->getKey()],
                function (array $stored) use ($user, $profile): Record {
                    $fresh = FinancialProfile::query()->whereKey($profile->getKey())->firstOrFail();
                    Gate::forUser($user)->authorize('createObligation', $fresh);

                    return Record::query()->where('profile_id', $fresh->getKey())->whereKey($stored['record_id'])->firstOrFail();
                },
            );
        });
    }
}

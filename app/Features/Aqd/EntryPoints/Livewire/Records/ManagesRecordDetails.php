<?php

declare(strict_types=1);

namespace App\Features\Aqd\EntryPoints\Livewire\Records;

use App\Features\Aqd\Actions\Data\AddObligationData;
use App\Features\Aqd\Actions\Data\SaveNoteData;
use App\Features\Aqd\Actions\Data\SetRecordVisibilityData;
use App\Features\Aqd\Actions\Data\UpdateRecordDetailsData;
use App\Features\Aqd\Actions\Obligations\AddObligation;
use App\Features\Aqd\Actions\Records\ArchiveRecord;
use App\Features\Aqd\Actions\Records\DeleteRecord;
use App\Features\Aqd\Actions\Records\RestoreRecord;
use App\Features\Aqd\Actions\Records\SaveNote;
use App\Features\Aqd\Actions\Records\SetRecordHandoverDisclosure;
use App\Features\Aqd\Actions\Records\SetRecordVisibility;
use App\Features\Aqd\Actions\Records\UpdateRecordDetails;
use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Domain\Enums\RecordVisibility;
use App\Features\Aqd\Domain\Enums\SubjectType;
use App\Features\Aqd\Domain\Queries\RecordShowData;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

trait ManagesRecordDetails
{
    public bool $editingDetails = false;

    public string $recordTitle = '';

    public ?string $recordDueOn = null;

    public string $recordNote = '';

    public RecordVisibility $visibility = RecordVisibility::Shared;

    public string $partDirection = Direction::Payable->value;

    public string $partSubjectType = SubjectType::Money->value;

    public string $partAmount = '';

    public string $partQuantityName = '';

    public string $partQuantityTotal = '';

    public string $partQuantityUnit = '';

    public bool $partIsFractionable = false;

    public string $partDoneCriteria = '';

    public ?string $partDueOn = null;

    public string $partNote = '';

    public string $obligationSubmissionKey = '';

    public function saveVisibility(SetRecordVisibility $setRecordVisibility): void
    {
        $user = $this->user();
        $this->record = $setRecordVisibility->handle($user, $this->record, SetRecordVisibilityData::fromInput([
            'visibility' => $this->visibility->value,
        ]));
    }

    public function toggleHandoverDisclosure(SetRecordHandoverDisclosure $setHandoverDisclosure): void
    {
        $this->record = $setHandoverDisclosure->handle($this->user(), $this->record, ! $this->record->is_handover_shared);
    }

    public function saveNote(SaveNote $saveNote): void
    {
        $user = $this->user();
        $this->record = $saveNote->handle($user, $this->record, SaveNoteData::fromInput([
            'note' => $this->recordNote,
        ]));
    }

    public function beginEditingDetails(): void
    {
        Gate::authorize('update', $this->record);
        $this->recordTitle = $this->record->title;
        $this->recordDueOn = $this->selectedObligation()->due_on?->toDateString();
        $this->editingDetails = true;
    }

    public function updateDetails(UpdateRecordDetails $updateRecordDetails): void
    {
        $user = $this->user();
        $this->record = $updateRecordDetails->handle($user, $this->record, UpdateRecordDetailsData::fromInput([
            'recordId' => $this->record->getKey(),
            'obligationId' => $this->selectedObligation()->getKey(),
            'title' => $this->recordTitle,
            'dueOn' => $this->recordDueOn,
        ]));
        $this->editingDetails = false;
        $this->record->load('obligations');
    }

    public function delete(DeleteRecord $deleteRecord): void
    {
        $user = $this->user();
        $deleteRecord->handle($user, $this->record);
        $this->redirectRoute('records.index', ['profile' => $this->profile], navigate: true);
    }

    public function restart(DeleteRecord $deleteRecord, RecordShowData $recordShowData): void
    {
        $user = $this->user();
        Gate::authorize('view', $this->record);
        $prefill = $recordShowData->prefill($this->record, $this->selectedObligationId);
        $deleteRecord->handle($user, $this->record, $this->selectedObligationId);
        session()->flash('record-prefill.'.$user->getKey().'.'.$this->profile->getKey(), $prefill);
        $this->redirectRoute('records.create', ['profile' => $this->profile], navigate: true);
    }

    public function addAnotherLikeThis(RecordShowData $recordShowData): void
    {
        Gate::authorize('createObligation', $this->profile);
        Gate::authorize('view', $this->record);
        session()->flash('record-prefill.'.$this->user()->getKey().'.'.$this->profile->getKey(), $recordShowData->prefill($this->record, $this->selectedObligationId));
        $this->redirectRoute('records.create', ['profile' => $this->profile], navigate: true);
    }

    public function archive(ArchiveRecord $archiveRecord): void
    {
        $user = $this->user();
        $this->record = $archiveRecord->handle($user, $this->record);
    }

    public function restore(RestoreRecord $restoreRecord): void
    {
        $user = $this->user();
        $this->record = $restoreRecord->handle($user, $this->record);
    }

    public function addObligation(AddObligation $addObligation): void
    {
        $user = $this->user();
        $addObligation->handle($user, $this->record, AddObligationData::fromInput([
            'direction' => $this->partDirection,
            'subjectType' => $this->partSubjectType,
            'amount' => $this->partAmount,
            'quantityName' => $this->partQuantityName,
            'quantityTotal' => $this->partQuantityTotal,
            'quantityUnit' => $this->partQuantityUnit,
            'isFractionable' => $this->partIsFractionable,
            'doneCriteria' => $this->partDoneCriteria,
            'dueOn' => $this->partDueOn,
            'note' => $this->partNote,
        ], (string) $this->profile->base_currency), $this->obligationSubmissionKey !== '' ? $this->obligationSubmissionKey : $this->obligationSubmissionKey = (string) Str::uuid());
        $this->obligationSubmissionKey = (string) Str::uuid();
        $this->reset([
            'partAmount', 'partQuantityName', 'partQuantityTotal', 'partQuantityUnit',
            'partDoneCriteria', 'partDueOn', 'partNote',
        ]);
        $this->partDirection = Direction::Payable->value;
        $this->partSubjectType = SubjectType::Money->value;
        $this->partIsFractionable = false;
        $this->record->refresh();
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Promises;

use App\Features\PromiseTracker\Actions\Data\AttachEvidenceData;
use App\Features\PromiseTracker\Actions\Evidence\AttachEvidence;
use App\Features\PromiseTracker\Actions\Evidence\DetachEvidence;
use App\Features\PromiseTracker\Actions\Evidence\ReleaseEvidenceFromQuarantine;
use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Domain\Queries\AttachmentVisibilityQuery;
use App\Features\PromiseTracker\Domain\Queries\PromiseShowData;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

trait ManagesPromiseEvidence
{
    public ?TemporaryUploadedFile $evidenceFile = null;

    public string $evidenceLinkUrl = '';

    public string $evidenceCategory = AttachmentCategory::Other->value;

    public bool $showEvidenceForm = false;

    #[Locked]
    public ?string $evidenceMovementId = null;

    #[Locked]
    public ?string $evidenceReturnId = null;

    public function prepareRecordEvidence(): void
    {
        Gate::authorize('update', $this->record);
        $this->showEvidenceForm = true;
        $this->evidenceMovementId = null;
        $this->evidenceReturnId = null;
    }

    public function prepareMovementEvidence(string $movementId, PromiseShowData $promiseShowData): void
    {
        Gate::authorize('update', $this->record);
        $promiseShowData->evidenceParent($this->record, $this->selectedObligationId, $movementId, null);
        $this->showEvidenceForm = true;
        $this->evidenceMovementId = $movementId;
        $this->evidenceReturnId = null;
    }

    public function prepareReturnEvidence(string $returnId, PromiseShowData $promiseShowData): void
    {
        Gate::authorize('update', $this->record);
        $promiseShowData->evidenceParent($this->record, $this->selectedObligationId, null, $returnId);
        $this->showEvidenceForm = true;
        $this->evidenceMovementId = null;
        $this->evidenceReturnId = $returnId;
    }

    public function evidenceTargetDescription(): string
    {
        if (! $this->showEvidenceForm) {
            return __('promises.evidence_target_choose');
        }

        return $this->evidenceMovementId !== null || $this->evidenceReturnId !== null
            ? __('promises.evidence_target_history')
            : __('promises.evidence_target_record');
    }

    public function saveEvidence(AttachEvidence $attachEvidence, PromiseShowData $promiseShowData): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $attachEvidence->handle($user, $promiseShowData->evidenceParent($this->record, $this->selectedObligationId, $this->evidenceMovementId, $this->evidenceReturnId), AttachEvidenceData::fromInput([
            'linkUrl' => $this->evidenceLinkUrl,
            'category' => $this->evidenceCategory,
        ], $this->evidenceFile));
        $this->reset(['evidenceFile', 'evidenceLinkUrl']);
        $this->evidenceCategory = AttachmentCategory::Other->value;
        $this->showEvidenceForm = false;
        $this->evidenceMovementId = null;
        $this->evidenceReturnId = null;
        $this->record->refresh();
    }

    public function releaseEvidence(string $attachmentId, ReleaseEvidenceFromQuarantine $releaseEvidence, AttachmentVisibilityQuery $attachments, RecordVisibilityQuery $records): void
    {
        abort_unless(Str::isUuid($attachmentId), 404);
        $user = $this->user();
        $recordIds = $records->forProfile($this->profile, $user)->whereKey($this->record->getKey())->select('records.id');
        $attachment = $attachments->forRecords($this->profile, $recordIds, false)->whereKey($attachmentId)->firstOrFail();
        $releaseEvidence->handle($user, $attachment);
        $this->record->refresh();
    }

    public function detachEvidence(string $attachmentId, DetachEvidence $detachEvidence, AttachmentVisibilityQuery $attachments, RecordVisibilityQuery $records): void
    {
        abort_unless(Str::isUuid($attachmentId), 404);
        $user = $this->user();
        $recordIds = $records->forProfile($this->profile, $user)->whereKey($this->record->getKey())->select('records.id');
        $attachment = $attachments->forRecords($this->profile, $recordIds, false)->whereKey($attachmentId)->firstOrFail();
        $detachEvidence->handle($user, $attachment);
        $this->record->refresh();
    }
}

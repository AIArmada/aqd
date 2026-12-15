<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Promises;

use App\Features\PromiseTracker\Actions\Data\RecordGuarantorData;
use App\Features\PromiseTracker\Actions\Data\SetObligationSharesData;
use App\Features\PromiseTracker\Actions\Obligations\SetObligationShares;
use App\Features\PromiseTracker\Actions\Records\AddRecordGuarantor;
use App\Features\PromiseTracker\Actions\Records\RemoveRecordGuarantor;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Money\HouseholdSplit;
use App\Features\PromiseTracker\Models\Obligation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait ManagesPromiseParticipants
{
    /** @var array<string, list<array{partyId: string, percentage: string}>> */
    public array $shareRows = [];

    public string $guarantorPartyId = '';

    public string $newGuarantorName = '';

    public function addShareRow(string $obligationId): void
    {
        Gate::authorize('update', $this->record);
        $this->shareObligation($obligationId);
        $this->shareRows[$obligationId] ??= [];
        $this->shareRows[$obligationId][] = ['partyId' => '', 'percentage' => ''];
    }

    public function removeShareRow(string $obligationId, int $index): void
    {
        Gate::authorize('update', $this->record);
        $this->shareObligation($obligationId);
        $rows = [];
        foreach ($this->shareRows[$obligationId] ?? [] as $rowIndex => $row) {
            if ($rowIndex !== $index) {
                $rows[] = $row;
            }
        }
        $this->shareRows[$obligationId] = $rows;
    }

    public function splitSharesEqually(string $obligationId, HouseholdSplit $split): void
    {
        Gate::authorize('update', $this->record);
        $this->shareObligation($obligationId);
        $this->validate([
            "shareRows.{$obligationId}" => ['sometimes', 'array', 'list'],
            "shareRows.{$obligationId}.*" => ['array:partyId,percentage', 'required_array_keys:partyId,percentage'],
            "shareRows.{$obligationId}.*.partyId" => ['present', 'string'],
            "shareRows.{$obligationId}.*.percentage" => ['present', 'string'],
        ]);
        $partyIds = [];
        foreach ($this->shareRows[$obligationId] ?? [] as $row) {
            if ($row['partyId'] !== '' && ! in_array($row['partyId'], $partyIds, true)) {
                $partyIds[] = $row['partyId'];
            }
        }

        if ($partyIds === []) {
            throw ValidationException::withMessages(['shares' => __('promises.split_equally_needs_parties')]);
        }

        $equalBps = $split->equal(10000, $partyIds);
        $this->shareRows[$obligationId] = array_map(static fn (string $partyId): array => [
            'partyId' => $partyId,
            'percentage' => $split->bpsToPercent($equalBps[$partyId]),
        ], $partyIds);
    }

    public function saveShares(string $obligationId, SetObligationShares $setObligationShares, HouseholdSplit $split): void
    {
        Gate::authorize('update', $this->record);
        $obligation = $this->shareObligation($obligationId);
        $this->validate([
            "shareRows.{$obligationId}" => ['sometimes', 'array', 'list'],
            "shareRows.{$obligationId}.*" => ['array:partyId,percentage', 'required_array_keys:partyId,percentage'],
            "shareRows.{$obligationId}.*.partyId" => ['present', 'string'],
            "shareRows.{$obligationId}.*.percentage" => ['present', 'string'],
        ]);
        $rows = $this->shareRows[$obligationId] ?? [];
        $shares = [];

        foreach ($rows as $index => $row) {
            if ($row['partyId'] === '' && $row['percentage'] === '') {
                continue;
            }
            try {
                $basisPoints = $split->percentToBps($row['percentage']);
            } catch (\InvalidArgumentException) {
                $basisPoints = 0;
            }
            if ($basisPoints < 1 || $row['partyId'] === '') {
                throw ValidationException::withMessages(["shareRows.{$obligationId}.{$index}.percentage" => __('promises.share_percent_invalid')]);
            }
            $shares[] = ['partyId' => $row['partyId'], 'shareBps' => $basisPoints];
        }

        $setObligationShares->handle($this->user(), $obligation, SetObligationSharesData::fromInput(['shares' => $shares]));
        $this->record->refresh();
        $this->record->load('partyLinks.party');
    }

    private function shareObligation(string $obligationId): Obligation
    {
        $obligation = $this->obligationForRecord($obligationId);
        abort_unless($obligation->subject_type === SubjectType::Money, 404);

        return $obligation;
    }

    public function addGuarantor(AddRecordGuarantor $addRecordGuarantor): void
    {
        $addRecordGuarantor->handle($this->user(), $this->record, RecordGuarantorData::fromInput([
            'partyId' => $this->guarantorPartyId === '' ? null : $this->guarantorPartyId,
            'partyName' => $this->newGuarantorName,
        ]));
        $this->reset(['guarantorPartyId', 'newGuarantorName']);
        $this->record->load('partyLinks.party');
    }

    public function removeGuarantor(string $linkId, RemoveRecordGuarantor $removeRecordGuarantor): void
    {
        abort_unless(Str::isUuid($linkId), 404);
        $link = $this->record->partyLinks()->whereKey($linkId)->where('role', PartyRole::Guarantor->value)->firstOrFail();
        $removeRecordGuarantor->handle($this->user(), $link);
        $this->record->load('partyLinks.party');
    }
}

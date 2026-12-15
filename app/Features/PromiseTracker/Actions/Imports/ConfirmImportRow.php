<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Imports;

use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use App\Features\PromiseTracker\Domain\Queries\BankReferenceDuplicate;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class ConfirmImportRow
{
    public function __construct(private readonly ProfileAccess $profileAccess, private readonly RecordMoneyMovement $recordMoneyMovement, private readonly BankReferenceDuplicate $bankReferenceDuplicate) {}

    public function handle(User $user, ImportRow $row): MoneyMovement
    {
        $row->loadMissing('batch.profile', 'suggestedObligation');
        $profile = $row->batch->profile;
        if ($row->batch->created_by !== $user->getKey() || ! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $row, $profile): MoneyMovement {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                throw new AuthorizationException;
            }
            $lockedRow = ImportRow::query()->whereKey($row->getKey())->lockForUpdate()->firstOrFail();
            $lockedRow->loadMissing('batch.profile', 'suggestedObligation');
            if ($lockedRow->batch->created_by !== $user->getKey() || $lockedRow->batch->profile_id !== $profile->getKey()) {
                throw new AuthorizationException;
            }
            if ($lockedRow->status === ImportRowStatus::Matched && $lockedRow->matched_movement_id !== null) {
                $existing = MoneyMovement::query()->whereKey($lockedRow->matched_movement_id)->with('obligation.record.profile')->firstOrFail();
                Gate::forUser($user)->authorize('recordMovement', $existing->obligation);

                return $existing;
            }

            if ($lockedRow->status !== ImportRowStatus::Pending || $lockedRow->suggestedObligation === null || $lockedRow->suggested_entry === null) {
                throw ValidationException::withMessages(['row' => 'Match a pending import row before confirming it.']);
            }

            $blockingUnknowns = array_values(array_intersect($lockedRow->unknown_fields ?? [], ['amount', 'date', 'currency', 'obligation']));
            if ($blockingUnknowns !== [] || $lockedRow->amount_minor === null || $lockedRow->currency === null || $lockedRow->occurred_on === null) {
                throw ValidationException::withMessages(['row' => 'This capture is incomplete. Fill in: '.implode(', ', $blockingUnknowns === [] ? ['amount', 'date', 'currency'] : $blockingUnknowns).'.']);
            }

            $lockedRow->suggestedObligation->loadMissing('moneySubject');
            $subjectCurrency = $lockedRow->suggestedObligation->moneySubject?->currency;
            if ($subjectCurrency !== null && $subjectCurrency !== $lockedRow->currency) {
                throw ValidationException::withMessages(['row' => 'This capture currency does not match the chosen promise currency.']);
            }

            if ($lockedRow->external_reference !== null && $this->bankReferenceDuplicate->exists(
                (string) $profile->getKey(),
                $lockedRow->external_reference,
                $lockedRow->amount_minor,
                $lockedRow->currency,
                $lockedRow->occurred_on->toDateString(),
                excludeImportRowId: (string) $lockedRow->getKey(),
            )) {
                throw ValidationException::withMessages(['row' => 'A movement with this bank reference, amount and date already exists in this workspace.']);
            }

            abort_unless($lockedRow->suggestedObligation->record->profile_id === $profile->getKey(), 404);
            $movement = $this->recordMoneyMovement->handle($user, $lockedRow->suggestedObligation, RecordMovementData::confirmed(
                $lockedRow->amount_minor,
                $lockedRow->currency,
                MoneyEntry::from($lockedRow->suggested_entry),
                $lockedRow->occurred_on->toDateString(),
                $lockedRow->description,
                ['verification_level' => VerificationLevel::Reported->value, 'import_row_id' => $lockedRow->getKey(), 'capture_source' => $lockedRow->source],
                'money_movement_recorded',
                $lockedRow->external_reference,
            ), 'import.confirm:'.(string) $lockedRow->getKey());
            $lockedRow->forceFill(['status' => ImportRowStatus::Matched, 'matched_movement_id' => $movement->getKey()])->save();

            return $movement;
        });
    }
}

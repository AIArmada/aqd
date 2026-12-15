<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Imports;

use App\Features\PromiseTracker\Actions\Data\AllocateCaptureRowData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Enums\VerificationLevel;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\BankReferenceDuplicate;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\CaptureOriginalPromoter;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class AllocateCaptureRow
{
    public function __construct(
        private readonly OutstandingBalance $outstandingBalance,
        private readonly ProfileAccess $profileAccess,
        private readonly RecordMoneyMovement $recordMoneyMovement,
        private readonly BankReferenceDuplicate $bankReferenceDuplicate,
        private readonly CaptureOriginalPromoter $originalPromoter,
    ) {}

    /** @return list<MoneyMovement> */
    public function handle(User $user, ImportRow $row, AllocateCaptureRowData $data): array
    {
        $row->loadMissing('batch.profile');
        $profile = $row->batch->profile;
        if ($row->batch->created_by !== $user->getKey() || ! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $row, $profile, $data): array {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                throw new AuthorizationException;
            }
            $lockedRow = ImportRow::query()->whereKey($row->getKey())->lockForUpdate()->firstOrFail();
            $lockedRow->loadMissing('batch');
            if ($lockedRow->batch->created_by !== $user->getKey() || $lockedRow->batch->profile_id !== $profile->getKey()) {
                throw new AuthorizationException;
            }
            if ($lockedRow->status !== ImportRowStatus::Pending) {
                throw ValidationException::withMessages(['allocations' => 'Only a pending capture can be allocated.']);
            }
            if ($lockedRow->amount_minor === null || $lockedRow->currency === null || $lockedRow->occurred_on === null) {
                throw ValidationException::withMessages(['allocations' => 'This capture is incomplete. Fill in its amount, currency and date before allocating it.']);
            }

            $obligationIds = array_map(static fn (array $allocation): string => $allocation['obligationId'], $data->allocations);
            if (count($obligationIds) !== count(array_unique($obligationIds))) {
                throw ValidationException::withMessages(['allocations' => 'Each promise can receive only one allocation from this capture.']);
            }

            $obligations = Obligation::query()
                ->whereIn('id', $obligationIds)
                ->whereHas('record', fn (Builder $query): Builder => $query->where('profile_id', $profile->getKey())->where('is_archived', false))
                ->with('moneySubject')
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (Obligation $obligation): string => (string) $obligation->getKey());
            if ($obligations->count() !== count($obligationIds)) {
                throw ValidationException::withMessages(['allocations' => 'Choose promises in this workspace.']);
            }

            $prepared = [];
            $totalMinor = 0;
            foreach ($data->allocations as $allocation) {
                $obligation = $obligations->get($allocation['obligationId']);
                if ($obligation === null) {
                    throw ValidationException::withMessages(['allocations' => 'Choose promises in this workspace.']);
                }
                if ($obligation->subject_type !== SubjectType::Money || $obligation->moneySubject === null || $obligation->moneySubject->currency !== $lockedRow->currency) {
                    throw ValidationException::withMessages(['allocations' => 'Allocations must be money promises in the capture currency.']);
                }
                try {
                    $money = Money::parseMajor($allocation['amount'], $lockedRow->currency);
                } catch (\InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['allocations.amount' => __($exception->getMessage())]);
                }
                if ($money->amountMinor <= 0) {
                    throw ValidationException::withMessages(['allocations.amount' => 'Enter a positive amount for each allocation.']);
                }
                $balance = $this->outstandingBalance->forObligation($obligation)[$lockedRow->currency] ?? 0;
                if ($balance === 0 || $money->amountMinor > abs($balance)) {
                    throw ValidationException::withMessages(['allocations.amount' => 'An allocation cannot exceed the outstanding balance of its promise.']);
                }
                $entry = $allocation['entry'] !== null
                    ? MoneyEntry::from($allocation['entry'])
                    : MoneyEntry::settlementFor($obligation->direction, $balance);
                $prepared[] = [$obligation, $money->amountMinor, $entry];
                $totalMinor += $money->amountMinor;
            }

            if ($totalMinor !== $lockedRow->amount_minor) {
                throw ValidationException::withMessages(['allocations' => 'Allocations must add up exactly to the capture amount.']);
            }

            if ($lockedRow->external_reference !== null && $this->bankReferenceDuplicate->exists(
                (string) $profile->getKey(),
                $lockedRow->external_reference,
                $lockedRow->amount_minor,
                $lockedRow->currency,
                $lockedRow->occurred_on->toDateString(),
                excludeImportRowId: (string) $lockedRow->getKey(),
            )) {
                throw ValidationException::withMessages(['allocations' => 'A movement with this bank reference, amount and date already exists in this workspace.']);
            }

            $movements = [];
            foreach ($prepared as [$obligation, $amountMinor, $entry]) {
                $movements[] = $this->recordMoneyMovement->handle($user, $obligation, RecordMovementData::confirmed(
                    $amountMinor,
                    $lockedRow->currency,
                    $entry,
                    $lockedRow->occurred_on->toDateString(),
                    $data->note ?? $lockedRow->description,
                    ['verification_level' => VerificationLevel::Reported->value, 'import_row_id' => $lockedRow->getKey(), 'capture_source' => $lockedRow->source, 'split_allocation' => true],
                    'money_movement_recorded',
                    $lockedRow->external_reference,
                ));
            }

            $this->originalPromoter->promote($lockedRow, $movements[0], $user);
            $lockedRow->forceFill([
                'status' => ImportRowStatus::Matched,
                'matched_movement_id' => $movements[0]->getKey(),
                'allocated_movement_ids' => array_map(static fn ($movement): string => (string) $movement->getKey(), $movements),
            ])->save();

            return $movements;
        });
    }
}

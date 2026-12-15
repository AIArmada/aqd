<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Imports;

use App\Features\PromiseTracker\Actions\Data\AssignImportRowData;
use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ImportMatcher;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class AssignImportRow
{
    public function __construct(
        private readonly ImportMatcher $importMatcher,
        private readonly ProfileAccess $profileAccess,
    ) {}

    public function handle(User $user, ImportRow $row, AssignImportRowData $data): ImportRow
    {
        $row->loadMissing('batch.profile');
        $profile = $row->batch->profile;
        if ($row->batch->created_by !== $user->getKey() || ! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($user, $row, $profile, $data): ImportRow {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            $lockedRow = ImportRow::query()->whereKey($row->getKey())->lockForUpdate()->firstOrFail();
            $lockedRow->loadMissing('batch');
            if ($lockedRow->batch->created_by !== $user->getKey() || $lockedRow->batch->profile_id !== $profile->getKey()) {
                throw new AuthorizationException;
            }
            if ($lockedRow->status !== ImportRowStatus::Pending) {
                throw ValidationException::withMessages(['row' => 'Only a pending capture can be edited.']);
            }

            $updates = [];
            $unknowns = array_values($lockedRow->unknown_fields ?? []);
            $lockedRow->loadMissing('suggestedObligation.moneySubject');
            $obligation = $lockedRow->suggestedObligation;

            if ($data->obligationId !== null) {
                $obligation = Obligation::query()
                    ->whereKey($data->obligationId)
                    ->whereHas('record', fn (Builder $query): Builder => $query->where('profile_id', $profile->getKey()))
                    ->with('moneySubject')
                    ->first();
                if ($obligation === null) {
                    throw ValidationException::withMessages(['obligationId' => 'Choose a promise in this workspace.']);
                }
                $updates['suggested_obligation_id'] = $obligation->getKey();
                $entry = $data->entry !== null
                    ? MoneyEntry::from($data->entry)
                    : ($obligation->direction->value === 'payable' ? MoneyEntry::Payment : MoneyEntry::Collection);
                $updates['suggested_entry'] = $entry->value;
                $unknowns = array_values(array_diff($unknowns, ['obligation']));
            } elseif ($data->entry !== null) {
                $updates['suggested_entry'] = $data->entry;
            }

            $subjectCurrency = $obligation?->moneySubject?->currency;
            $effectiveCurrency = $data->currency ?? $lockedRow->currency ?? $subjectCurrency;
            if ($subjectCurrency !== null && $effectiveCurrency !== null && $effectiveCurrency !== $subjectCurrency) {
                throw ValidationException::withMessages(['currency' => 'This capture currency does not match the chosen promise currency.']);
            }
            if ($data->currency !== null && $data->amount === null && $lockedRow->amount_minor !== null && $lockedRow->currency !== null && $data->currency !== $lockedRow->currency) {
                throw ValidationException::withMessages(['currency' => 'Changing the currency requires re-entering the amount in the new currency, so minor units are never reinterpreted.']);
            }

            if ($data->amount !== null) {
                $currency = $effectiveCurrency;
                if ($currency === null) {
                    throw ValidationException::withMessages(['currency' => 'Choose a currency before setting an amount.']);
                }
                try {
                    $updates['amount_minor'] = Money::parseMajor($data->amount, $currency)->amountMinor;
                } catch (\InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['amount' => __($exception->getMessage())]);
                }
                $updates['amount_major'] = $data->amount;
                $unknowns = array_values(array_diff($unknowns, ['amount']));
            }
            if ($data->occurredOn !== null) {
                $updates['occurred_on'] = $data->occurredOn;
                $unknowns = array_values(array_diff($unknowns, ['date']));
            }
            if ($data->currency !== null) {
                $updates['currency'] = $data->currency;
                $unknowns = array_values(array_diff($unknowns, ['currency']));
                if ($data->amount === null && $lockedRow->amount_minor === null && $lockedRow->amount_major !== null) {
                    try {
                        $updates['amount_minor'] = Money::parseMajor($lockedRow->amount_major, $data->currency)->amountMinor;
                    } catch (\InvalidArgumentException $exception) {
                        throw ValidationException::withMessages(['amount' => __($exception->getMessage())]);
                    }
                    $unknowns = array_values(array_diff($unknowns, ['amount']));
                }
            } elseif ($subjectCurrency !== null && $lockedRow->currency === null && $data->obligationId !== null) {
                $updates['currency'] = $subjectCurrency;
                $unknowns = array_values(array_diff($unknowns, ['currency']));
                if ($data->amount === null && $lockedRow->amount_minor === null && $lockedRow->amount_major !== null) {
                    try {
                        $updates['amount_minor'] = Money::parseMajor($lockedRow->amount_major, $subjectCurrency)->amountMinor;
                    } catch (\InvalidArgumentException $exception) {
                        throw ValidationException::withMessages(['amount' => __($exception->getMessage())]);
                    }
                    $unknowns = array_values(array_diff($unknowns, ['amount']));
                }
            }
            if ($data->description !== null) {
                $updates['description'] = $data->description;
                $unknowns = array_values(array_diff($unknowns, ['subject']));
            }
            if ($data->partyName !== null) {
                $updates['party_name'] = $data->partyName;
                $unknowns = array_values(array_diff($unknowns, ['party']));
            }
            if ($data->direction !== null) {
                $updates['direction'] = $data->direction;
                $unknowns = array_values(array_diff($unknowns, ['direction']));
            }

            if ($obligation !== null) {
                $effectiveAmount = $updates['amount_minor'] ?? $lockedRow->amount_minor;
                $effectiveCurrency = $updates['currency'] ?? $lockedRow->currency ?? $subjectCurrency;
                $effectiveDate = isset($updates['occurred_on']) ? (string) $updates['occurred_on'] : $lockedRow->occurred_on?->toDateString();
                $isDuplicate = $this->importMatcher->isPossibleDuplicate($lockedRow, $obligation, $effectiveAmount, $effectiveCurrency, $effectiveDate);
                $unknowns = $isDuplicate
                    ? array_values(array_unique([...$unknowns, 'possible_duplicate']))
                    : array_values(array_diff($unknowns, ['possible_duplicate']));
            }

            $updates['unknown_fields'] = $unknowns;
            $lockedRow->forceFill($updates)->save();

            return $lockedRow->refresh();
        });
    }
}

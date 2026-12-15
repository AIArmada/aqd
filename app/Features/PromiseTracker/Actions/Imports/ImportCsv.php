<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Imports;

use App\Features\PromiseTracker\Actions\Data\ImportCsvData;
use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Money\Currency;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\StringNormalizer;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportBatch;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ImportMatcher;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class ImportCsv
{
    public function __construct(private readonly ProfileAccess $profileAccess, private readonly ImportMatcher $importMatcher) {}

    public function handle(User $user, FinancialProfile $profile, ImportCsvData $data): ImportBatch
    {
        if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        $path = $data->file->getRealPath();
        if ($path === false) {
            throw ValidationException::withMessages(['file' => 'The CSV could not be read.']);
        }
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw ValidationException::withMessages(['file' => 'The CSV could not be read.']);
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages(['file' => 'The CSV could not be opened.']);
        }
        try {
            $header = fgetcsv($handle, escape: '');
            $offset = ftell($handle);
            if ($offset === false) {
                throw ValidationException::withMessages(['file' => 'The CSV could not be read.']);
            }
            $required = ['occurred_on', 'currency', 'description'];
            $hasMinorAmount = is_array($header) && in_array('amount_minor', $header, true);
            $hasMajorAmount = is_array($header) && in_array('amount', $header, true);
            if ($header === false || in_array(null, $header, true) || in_array('', $header, true) || count(array_unique($header)) !== count($header) || array_diff($required, $header) !== [] || $hasMinorAmount === $hasMajorAmount) {
                throw ValidationException::withMessages(['file' => __('promises.csv_header_invalid')]);
            }
            $positions = array_flip($header);

            return DB::transaction(function () use ($user, $profile, $hash, $data, $handle, $offset, $positions, $hasMinorAmount): ImportBatch {
                if (fseek($handle, $offset) !== 0) {
                    throw ValidationException::withMessages(['file' => 'The CSV could not be read.']);
                }
                $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
                if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                    throw new AuthorizationException;
                }
                $existing = ImportBatch::query()->where('profile_id', $profile->getKey())->where('source_hash', $hash)->first();
                if ($existing !== null) {
                    if ($existing->created_by !== $user->getKey()) {
                        throw ValidationException::withMessages(['file' => __('app.import_unavailable')]);
                    }

                    return $existing->load('rows');
                }

                $batch = ImportBatch::query()->create(['profile_id' => $profile->getKey(), 'created_by' => $user->getKey(), 'source_hash' => $hash, 'source' => 'csv', 'filename' => $data->file->getClientOriginalName(), 'row_count' => 0]);
                $count = 0;
                $rowNumber = 1;
                while (($row = fgetcsv($handle, escape: '')) !== false) {
                    $rowNumber++;
                    if ($row === [null] || count(array_filter($row, static fn (mixed $value): bool => $value !== null && StringNormalizer::trimmed((string) $value) !== '')) === 0) {
                        continue;
                    }
                    $currency = StringNormalizer::uppercaseTrimmed((string) ($row[$positions['currency']] ?? ''));
                    if (! Currency::isSupported($currency)) {
                        throw ValidationException::withMessages(['file' => __('promises.csv_row_currency_invalid', ['row' => $rowNumber])]);
                    }
                    if ($hasMinorAmount) {
                        $amount = filter_var($row[$positions['amount_minor']] ?? null, FILTER_VALIDATE_INT);
                        if ($amount === false || $amount <= 0) {
                            throw ValidationException::withMessages(['file' => __('promises.csv_row_amount_invalid', ['row' => $rowNumber])]);
                        }
                    } else {
                        try {
                            $money = Money::parseMajor(trim((string) ($row[$positions['amount']] ?? '')), $currency);
                        } catch (\InvalidArgumentException) {
                            throw ValidationException::withMessages(['file' => __('promises.csv_row_amount_invalid', ['row' => $rowNumber])]);
                        }
                        $amount = $money->amountMinor;
                        if ($amount <= 0) {
                            throw ValidationException::withMessages(['file' => __('promises.csv_row_amount_invalid', ['row' => $rowNumber])]);
                        }
                    }
                    $occurredOn = $this->parseDate((string) ($row[$positions['occurred_on']] ?? ''), $rowNumber);
                    $description = StringNormalizer::optionalTrimmed($row[$positions['description']] ?? null);
                    $reference = isset($positions['reference']) ? StringNormalizer::optionalTrimmed($row[$positions['reference']] ?? null) : null;
                    $partyName = isset($positions['party_name']) ? StringNormalizer::optionalTrimmed($row[$positions['party_name']] ?? null) : null;
                    $rowHash = hash('sha256', implode('|', [$occurredOn, (string) $amount, $currency, (string) $description, (string) $reference, (string) $partyName]));
                    $duplicate = ImportRow::query()
                        ->whereHas('batch', fn (Builder $query): Builder => $query->where('profile_id', $profile->getKey())->where('created_by', $user->getKey()))
                        ->where('row_hash', $rowHash)
                        ->where('status', '!=', ImportRowStatus::Dismissed->value)
                        ->exists();
                    if ($duplicate) {
                        continue;
                    }
                    $unknowns = [];
                    if ($description === null) {
                        $unknowns[] = 'subject';
                    }
                    if ($partyName === null && $description === null) {
                        $unknowns[] = 'party';
                    }
                    $batch->rows()->create([
                        'occurred_on' => $occurredOn,
                        'amount_minor' => $amount,
                        'currency' => $currency,
                        'description' => $description,
                        'source' => 'csv',
                        'external_reference' => $reference,
                        'row_hash' => $rowHash,
                        'unknown_fields' => $unknowns,
                        'party_name' => $partyName,
                        'locale' => $user->locale,
                    ]);
                    $count++;
                }
                $this->importMatcher->suggestForBatch($batch, $user);
                $batch->forceFill(['row_count' => $count])->save();

                return $batch->load('rows');
            }, attempts: 3);
        } finally {
            fclose($handle);
        }
    }

    private function parseDate(string $value, int $rowNumber): string
    {
        $value = trim($value);
        foreach (['Y-m-d', 'd/m/Y', 'd M Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
            } catch (Throwable) {
                continue;
            }
            $errors = Carbon::getLastErrors();
            if ($date !== null && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->toDateString();
            }
        }

        throw ValidationException::withMessages(['file' => __('promises.csv_row_date_invalid', ['row' => $rowNumber])]);
    }
}

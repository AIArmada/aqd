<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Imports;

use App\Features\PromiseTracker\Actions\Data\CaptureItemData;
use App\Features\PromiseTracker\Domain\Enums\ImportRowStatus;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportBatch;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ImportMatcher;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class CreateCaptureItem
{
    public function __construct(
        private readonly ProfileAccess $profileAccess,
        private readonly ImportMatcher $importMatcher,
    ) {}

    public function handle(User $user, FinancialProfile $profile, CaptureItemData $data, ?string $originalPath = null, ?string $originalQuarantineStatus = null): ImportRow
    {
        if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
            throw new AuthorizationException;
        }

        $amountMinor = null;
        if ($data->amount !== null && $data->currency !== null) {
            try {
                $amountMinor = Money::parseMajor($data->amount, $data->currency)->amountMinor;
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['amount' => __($exception->getMessage())]);
            }
        }

        $payload = [
            'partyName' => $data->partyName,
            'amount' => $data->amount,
            'currency' => $data->currency,
            'occurredOn' => $data->occurredOn,
            'direction' => $data->direction,
            'description' => $data->description,
            'externalReference' => $data->externalReference,
            'source' => $data->source->value,
        ];
        $sourceHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $rowHash = hash('sha256', implode('|', [
            (string) ($data->occurredOn ?? ''),
            $amountMinor === null ? '' : (string) $amountMinor,
            (string) ($data->currency ?? ''),
            (string) ($data->description ?? ''),
            (string) ($data->externalReference ?? ''),
            (string) ($data->partyName ?? ''),
        ]));

        return DB::transaction(function () use ($user, $profile, $data, $amountMinor, $sourceHash, $rowHash, $originalPath, $originalQuarantineStatus): ImportRow {
            $profile = FinancialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();
            if (! $this->profileAccess->can($user, $profile, [MemberRole::Owner, MemberRole::Editor])) {
                throw new AuthorizationException;
            }

            $batch = ImportBatch::query()->create([
                'profile_id' => $profile->getKey(),
                'created_by' => $user->getKey(),
                'source_hash' => $sourceHash,
                'source' => $data->source->value,
                'filename' => 'manual-capture',
                'row_count' => 1,
            ]);

            $row = $batch->rows()->create([
                'occurred_on' => $data->occurredOn,
                'amount_minor' => $amountMinor,
                'amount_major' => $data->amount,
                'currency' => $data->currency,
                'description' => $data->description,
                'status' => ImportRowStatus::Pending,
                'source' => $data->source->value,
                'external_reference' => $data->externalReference,
                'row_hash' => $rowHash,
                'unknown_fields' => $data->unknowns(),
                'party_name' => $data->partyName,
                'direction' => $data->direction,
                'locale' => $user->locale,
                'field_provenance' => $data->fieldProvenance !== [] ? $data->fieldProvenance : $this->defaultProvenance($data),
                'original_path' => $originalPath,
                'original_quarantine_status' => $originalQuarantineStatus ?? 'pending',
            ]);

            if ($amountMinor !== null && $data->currency !== null && $data->occurredOn !== null) {
                $this->importMatcher->suggestForBatch($batch, $user);
                $row->refresh();
            }

            return $row;
        });
    }

    /** @return array<string, string> */
    private function defaultProvenance(CaptureItemData $data): array
    {
        $provenance = [];
        if ($data->partyName !== null) {
            $provenance['party'] = 'manual';
        }
        if ($data->amount !== null) {
            $provenance['amount'] = 'manual';
        }
        if ($data->currency !== null) {
            $provenance['currency'] = 'manual';
        }
        if ($data->occurredOn !== null) {
            $provenance['date'] = 'manual';
        }
        if ($data->direction !== null) {
            $provenance['direction'] = 'manual';
        }
        if ($data->description !== null) {
            $provenance['subject'] = 'manual';
        }
        if ($data->externalReference !== null) {
            $provenance['reference'] = 'manual';
        }

        return $provenance;
    }
}

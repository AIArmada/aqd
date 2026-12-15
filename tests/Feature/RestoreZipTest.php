<?php

namespace Tests\Feature;

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\GenerateInstalmentScheduleData;
use App\Features\PromiseTracker\Actions\Data\ImportProfileExportData;
use App\Features\PromiseTracker\Actions\Data\OffsetObligationsData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Data\RecordQuantityReturnData;
use App\Features\PromiseTracker\Actions\Data\SetObligationSharesData;
use App\Features\PromiseTracker\Actions\Imports\ImportProfileExport;
use App\Features\PromiseTracker\Actions\Money\GenerateInstalmentSchedule;
use App\Features\PromiseTracker\Actions\Money\OffsetObligations;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Obligations\SetObligationShares;
use App\Features\PromiseTracker\Actions\Quantities\ReturnQuantity;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Domain\Attachments\EvidenceUploadIntent;
use App\Features\PromiseTracker\Domain\Enums\AttachmentCategory;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Queries\AgreementSnapshot;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\Queries\OutstandingQuantity;
use App\Features\PromiseTracker\Domain\Queries\ProfileArchiveLimits;
use App\Features\PromiseTracker\Domain\Queries\ProfileExport;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\ProfileExportController;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;

class RestoreZipTest extends TestCase
{
    use RefreshDatabase;

    public function test_zip_restore_preserves_balances_files_instalment_paid_amounts_and_splits(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $profile->forceFill(['country_code' => 'SG'])->save();
        $firstParty = $profile->parties()->create([
            'kind' => PartyKind::Individual,
            'display_name' => 'First split party',
            'status' => PartyStatus::Active,
        ]);
        $secondParty = $profile->parties()->create([
            'kind' => PartyKind::Individual,
            'display_name' => 'Second split party',
            'status' => PartyStatus::Active,
        ]);
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => $firstParty->display_name,
            'partyId' => $firstParty->getKey(),
            'visibility' => 'shared',
            'purpose' => 'Restorable promise',
            'direction' => Direction::Payable->value,
            'amount' => '100.01',
        ], (string) $profile->base_currency));
        $obligation = $record->obligations->firstOrFail();
        app(SetObligationShares::class)->handle($user, $obligation, SetObligationSharesData::fromInput([
            'shares' => [
                ['partyId' => $firstParty->getKey(), 'shareBps' => 6000],
                ['partyId' => $secondParty->getKey(), 'shareBps' => 4000],
            ],
        ]));
        app(GenerateInstalmentSchedule::class)->handle($user, $obligation, GenerateInstalmentScheduleData::fromInput([
            'count' => 2,
            'frequency' => 'weekly',
            'firstDueOn' => today()->addWeek()->toDateString(),
            'payDayOfMonth' => '',
        ]));
        app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::settlement(1000, 'MYR', today()->toDateString()));
        $fileBytes = "receipt bytes\0\xFF";
        $diskPath = 'attachments/source/receipt.bin';
        Storage::disk('private')->put($diskPath, $fileBytes);
        $record->attachments()->create([
            'profile_id' => $profile->getKey(),
            'disk_path' => $diskPath,
            'link_url' => null,
            'original_name' => 'receipt.bin',
            'mime' => 'application/octet-stream',
            'size_bytes' => strlen($fileBytes),
            'category' => AttachmentCategory::Other,
            'recorded_by' => $user->getKey(),
            'created_at' => now(),
        ]);
        ObligationChargeTerm::factory()->create([
            'obligation_id' => $obligation->getKey(),
            'mode' => 'manual',
            'kind' => 'interest',
            'rate' => '0.01000000',
            'basis' => 'reducing_simple',
            'period' => 'monthly',
            'terms_hash' => 'source-terms-hash',
        ]);
        $acknowledgedShare = app(CreateRecordShare::class)->handle(
            $user,
            $record,
            CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]),
        )['share'];
        $snapshot = app(AgreementSnapshot::class)->forRecord($record);
        $acknowledgedShare->forceFill([
            'acknowledged_hash' => app(AgreementSnapshot::class)->hash($snapshot),
            'acknowledged_snapshot' => $snapshot,
            'acknowledged_at' => now(),
            'acknowledged_name' => 'Counterparty',
        ])->save();
        $disputedShare = app(CreateRecordShare::class)->handle(
            $user,
            $record,
            CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]),
        )['share'];
        $disputedShare->forceFill([
            'disputed_at' => now(),
            'disputed_obligation_id' => $obligation->getKey(),
            'disputed_name' => 'Counterparty',
            'dispute_note' => 'The date needs review.',
        ])->save();
        $record->forceFill(['is_archived' => true])->save();
        $obligation->forceFill(['status' => ObligationStatus::Paused])->save();
        $sourceBalance = app(OutstandingBalance::class)->forObligation($obligation->fresh());

        $response = $this->actingAs($user)->get(route('profile.exports.zip', $profile));
        $response->assertOk()->assertHeader('Content-Type', 'application/zip');
        self::assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $archivePath = $response->baseResponse->getFile()->getPathname();
        $archiveBytes = file_get_contents($archivePath);
        self::assertIsString($archiveBytes);
        @unlink($archivePath);

        $restored = app(ImportProfileExport::class)->handle($user, ImportProfileExportData::fromInput([
            'file' => UploadedFile::fake()->createWithContent('ipromise-profile.zip', $archiveBytes),
        ]));
        self::assertSame('SG', $restored->country_code);
        $restoredRecord = $restored->records()->where('title', 'Restorable promise')->firstOrFail();
        $restoredObligation = $restoredRecord->obligations()->firstOrFail();

        self::assertTrue($restoredRecord->is_archived);
        self::assertSame(ObligationStatus::Paused, $restoredObligation->status);
        self::assertSame($sourceBalance, app(OutstandingBalance::class)->forObligation($restoredObligation));
        $restoredShares = $restoredObligation->shares()->with('party')->get()
            ->map(static fn ($share): array => [
                'party' => $share->party->display_name,
                'share_bps' => (int) $share->share_bps,
            ])
            ->sortBy('party')
            ->values()
            ->all();
        self::assertSame([
            ['party' => 'First split party', 'share_bps' => 6000],
            ['party' => 'Second split party', 'share_bps' => 4000],
        ], $restoredShares);
        self::assertSame(1000, (int) $restoredObligation->instalments()->sum('paid_minor'));
        self::assertSame(2, (int) $restoredObligation->instalments()->count());
        self::assertSame(1000, (int) $restoredObligation->instalments()->firstOrFail()->allocations()->sum('amount_minor'));
        self::assertSame('reducing_simple', $restoredObligation->chargeTerms->basis);
        self::assertSame('0.01000000', (string) $restoredObligation->chargeTerms->rate);
        self::assertNotSame('source-terms-hash', $restoredObligation->chargeTerms->terms_hash);
        self::assertFalse($restoredObligation->chargeTerms->is_formal);
        self::assertArrayNotHasKey(
            'record_count',
            $restored->activityEntries()->where('action', 'profile_restored')->firstOrFail()->after,
        );
        self::assertSame(1, (int) $restoredRecord->shares()->where('acknowledged_name', 'Counterparty')->count());
        self::assertSame(1, (int) $restoredRecord->shares()->where('dispute_note', 'The date needs review.')->whereIn('disputed_obligation_id', $restoredRecord->obligations()->select('id'))->count());
        $restoredAttachment = Attachment::query()->where('profile_id', $restored->getKey())->firstOrFail();
        self::assertSame($fileBytes, Storage::disk('private')->get((string) $restoredAttachment->disk_path));
        $markers = Storage::disk('private')->files(EvidenceUploadIntent::DIRECTORY);
        self::assertCount(1, $markers);
        self::assertSame($restoredAttachment->disk_path, Storage::disk('private')->get($markers[0]));
    }

    public function test_zip_restore_preserves_reciprocal_offsets_and_rejects_corrupted_pairs(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $payable = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Offset counterparty',
            'purpose' => 'Payable',
            'direction' => Direction::Payable->value,
            'amount' => '100.00',
        ], 'MYR'))->obligations()->firstOrFail();
        $receivable = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Offset counterparty',
            'purpose' => 'Receivable',
            'direction' => Direction::Receivable->value,
            'amount' => '100.00',
        ], 'MYR'))->obligations()->firstOrFail();
        $pair = app(OffsetObligations::class)->handle($user, OffsetObligationsData::fromInput([
            'payableObligationId' => $payable->getKey(),
            'receivableObligationId' => $receivable->getKey(),
            'amount' => '25.00',
            'currency' => 'MYR',
            'occurredOn' => today($profile->timezone)->toDateString(),
            'agreementAttested' => true,
        ]));
        $payload = app(ProfileExport::class)->payload($profile, $user);
        $restored = $this->restorePayload($user, $payload);
        $restoredPayable = $restored->records()->where('title', 'Payable')->firstOrFail()->obligations()->firstOrFail();
        $restoredReceivable = $restored->records()->where('title', 'Receivable')->firstOrFail()->obligations()->firstOrFail();
        $first = $restoredPayable->moneyMovements()->where('entry', MoneyEntry::Offset->value)->firstOrFail();
        $second = $restoredReceivable->moneyMovements()->where('entry', MoneyEntry::Offset->value)->firstOrFail();

        self::assertSame($second->getKey(), $first->linked_movement_id);
        self::assertSame($first->getKey(), $second->linked_movement_id);
        self::assertSame(7500, app(OutstandingBalance::class)->forObligation($restoredPayable)['MYR']);
        self::assertSame(7500, app(OutstandingBalance::class)->forObligation($restoredReceivable)['MYR']);

        $profileCount = $user->financialProfiles()->count();
        try {
            $this->restorePayload($user, array_replace($payload, ['restorable' => false]));
            self::fail('A partial offset export must not be restored.');
        } catch (ValidationException $exception) {
            self::assertSame(__('promises.restore_export_partial'), $exception->errors()['file'][0]);
            self::assertSame($profileCount, $user->financialProfiles()->count());
        }

        foreach ([
            ['linked_movement_id' => null],
            ['linked_movement_id' => $pair['payable']->getKey()],
            ['amount_minor' => 2501],
            ['entry' => MoneyEntry::Payment->value],
            ['calculation' => ['counterparty_agreement_attested' => false]],
        ] as $mutation) {
            $corrupted = $payload;
            foreach ($corrupted['records'] as &$record) {
                foreach ($record['obligations'] as &$obligation) {
                    foreach ($obligation['confirmed_movements'] as &$movement) {
                        if ($movement['id'] === $pair['payable']->getKey()) {
                            $movement = array_replace($movement, $mutation);
                        }
                    }
                    unset($movement);
                }
                unset($obligation);
            }
            unset($record);

            try {
                $this->restorePayload($user, $corrupted);
                self::fail('A corrupted offset pair must not be restored.');
            } catch (ValidationException $exception) {
                self::assertSame(__('promises.restore_zip_invalid'), $exception->errors()['file'][0]);
                self::assertSame($profileCount, $user->financialProfiles()->count());
            }
        }
    }

    public function test_zip_restore_rejects_duplicate_graph_ids_and_inconsistent_allocations(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        foreach (['First restore promise', 'Second restore promise'] as $name) {
            $obligation = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
                'partyName' => $name,
                'direction' => Direction::Payable->value,
                'amount' => '100.00',
            ], 'MYR'))->obligations()->firstOrFail();
            app(GenerateInstalmentSchedule::class)->handle($user, $obligation, GenerateInstalmentScheduleData::fromInput([
                'count' => 2,
                'frequency' => 'weekly',
                'firstDueOn' => today()->addWeek()->toDateString(),
                'payDayOfMonth' => '',
            ]));
            app(RecordMoneyMovement::class)->handle($user, $obligation, RecordMovementData::settlement(1000, 'MYR', today()->toDateString()));
        }

        $payload = app(ProfileExport::class)->payload($profile, $user);
        $this->restorePayload($user, $payload);
        $profileCount = $user->financialProfiles()->count();

        foreach (['record', 'obligation', 'instalment', 'duplicate_sequence', 'duplicate_party_link', 'allocation_amount', 'missing_allocation', 'foreign_allocation', 'duplicate_allocation'] as $mutation) {
            $corrupted = $payload;
            $first = &$corrupted['records'][0];
            $second = &$corrupted['records'][1];
            $instalment = &$first['obligations'][0]['instalments'][0];

            match ($mutation) {
                'record' => $second['id'] = $first['id'],
                'obligation' => $second['obligations'][0]['id'] = $first['obligations'][0]['id'],
                'instalment' => $second['obligations'][0]['instalments'][0]['id'] = $instalment['id'],
                'duplicate_sequence' => $first['obligations'][0]['instalments'][1]['sequence'] = $instalment['sequence'],
                'duplicate_party_link' => $first['parties'][] = $first['parties'][0],
                'allocation_amount' => $instalment['allocations'][0]['amount_minor'] = 1001,
                'missing_allocation' => $instalment['allocations'] = [],
                'foreign_allocation' => $instalment['allocations'][0]['movement_id'] = $second['obligations'][0]['instalments'][0]['allocations'][0]['movement_id'],
                'duplicate_allocation' => $instalment['allocations'][] = $instalment['allocations'][0],
            };
            unset($instalment, $first, $second);

            try {
                $this->restorePayload($user, $corrupted);
                self::fail('Invalid graph accepted: '.$mutation);
            } catch (ValidationException $exception) {
                self::assertSame(__('promises.restore_zip_invalid'), $exception->errors()['file'][0]);
                self::assertSame($profileCount, $user->financialProfiles()->count());
            }
        }
    }

    public function test_zip_restore_rejects_invalid_charge_terms_before_persisting(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Restore charge validation',
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
        ], 'MYR'));
        ObligationChargeTerm::factory()->create([
            'obligation_id' => $record->obligations()->sole()->getKey(),
            'mode' => 'auto_propose',
            'kind' => 'interest',
            'basis' => 'flat',
            'period' => 'monthly',
            'rate' => '0.01000000',
        ]);
        $payload = app(ProfileExport::class)->payload($profile, $user);
        foreach (['mode' => 'invalid', 'kind' => 'invalid', 'basis' => 'invalid', 'rate' => 'not-a-decimal', 'grace_days' => -1, 'cap_minor' => -1, 'penalty_kind' => 'invalid'] as $field => $value) {
            $corrupted = $payload;
            $corrupted['records'][0]['obligations'][0]['charge_terms'][$field] = $value;
            try {
                $this->restorePayload($user, $corrupted);
                self::fail('Invalid charge terms accepted: '.$field);
            } catch (ValidationException $exception) {
                self::assertSame(__('promises.restore_zip_invalid'), $exception->errors()['file'][0]);
                self::assertSame(1, $user->financialProfiles()->count());
            }
        }
    }

    public function test_invalid_attachment_metadata_is_rejected_before_creating_evidence_upload_intents(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Evidence rollback',
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
        ], 'MYR'));
        $bytes = 'receipt bytes';
        $path = 'attachments/source/receipt.txt';
        Storage::disk('private')->put($path, $bytes);
        $attachment = $record->attachments()->create([
            'profile_id' => $profile->getKey(),
            'disk_path' => $path,
            'original_name' => 'receipt.txt',
            'mime' => 'text/plain',
            'size_bytes' => strlen($bytes),
            'category' => AttachmentCategory::Other,
            'recorded_by' => $user->getKey(),
            'created_at' => now(),
        ]);
        $payload = app(ProfileExport::class)->payload($profile, $user);
        $payload['attachments'][0]['category'] = 'invalid-category';

        $zipPath = tempnam(sys_get_temp_dir(), 'rollback-profile-export-');
        self::assertIsString($zipPath);
        $zip = new ZipArchive;
        self::assertSame(true, $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('export.json', json_encode($payload, JSON_THROW_ON_ERROR));
        $zip->addFromString('files/'.$attachment->getKey().'/receipt.txt', $bytes);
        $zip->close();

        try {
            app(ImportProfileExport::class)->handle($user, ImportProfileExportData::fromInput([
                'file' => new UploadedFile($zipPath, 'rollback.zip', 'application/zip', UPLOAD_ERR_OK, true),
            ]));
            self::fail('An invalid evidence category must roll back restoration.');
        } catch (ValidationException $exception) {
            self::assertSame(__('promises.restore_zip_invalid'), $exception->errors()['file'][0]);
            self::assertSame(1, $user->financialProfiles()->count());
            self::assertSame(1, Attachment::query()->count());
            self::assertSame([], Storage::disk('private')->files(EvidenceUploadIntent::DIRECTORY));
            self::assertSame([$path], Storage::disk('private')->allFiles('attachments'));
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_zip_restore_rejects_an_oversized_expanded_manifest_before_decoding(): void
    {
        $user = User::factory()->create();
        $zipPath = tempnam(sys_get_temp_dir(), 'oversized-profile-export-');
        self::assertIsString($zipPath);
        $zip = new ZipArchive;
        self::assertSame(true, $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('export.json', str_repeat(' ', 16777217));
        $zip->close();

        try {
            app(ImportProfileExport::class)->handle($user, ImportProfileExportData::fromInput([
                'file' => new UploadedFile($zipPath, 'oversized.zip', 'application/zip', UPLOAD_ERR_OK, true),
            ]));
            self::fail('The expanded manifest limit must be enforced before parsing.');
        } catch (ValidationException $exception) {
            self::assertSame(__('promises.restore_expanded_too_large'), $exception->errors()['file'][0]);
            self::assertSame(1, $user->financialProfiles()->count());
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_zip_restore_rejects_links_outside_the_canonical_evidence_url_contract(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Evidence link restore',
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
        ], 'MYR'));
        $record->attachments()->create([
            'profile_id' => $profile->getKey(),
            'link_url' => 'https://example.test/receipt',
            'original_name' => 'receipt',
            'category' => AttachmentCategory::Other,
            'recorded_by' => $user->getKey(),
            'created_at' => now(),
        ]);
        $payload = app(ProfileExport::class)->payload($profile, $user);
        $restored = $this->restorePayload($user, $payload);
        self::assertSame('https://example.test/receipt', $restored->attachments()->sole()->link_url);
        $profileCount = $user->financialProfiles()->count();

        foreach (['javascript:alert(1)', 'ftp://example.test/receipt', 'https://'] as $link) {
            $corrupted = $payload;
            $corrupted['attachments'][0]['link_url'] = $link;
            try {
                $this->restorePayload($user, $corrupted);
                self::fail('Invalid evidence link accepted.');
            } catch (ValidationException $exception) {
                self::assertSame(__('promises.restore_zip_invalid'), $exception->errors()['file'][0]);
                self::assertSame($profileCount, $user->financialProfiles()->count());
            }
        }
    }

    public function test_zip_restore_rejects_out_of_range_balances_without_persisting_a_profile(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Maximum restore',
            'direction' => Direction::Payable->value,
            'amount' => '92233720368547758.07',
        ], 'MYR'));
        $payload = app(ProfileExport::class)->payload($profile, $user);
        $movement = $payload['records'][0]['obligations'][0]['confirmed_movements'][0];
        $movement['id'] = (string) Str::uuid();
        $movement['entry'] = MoneyEntry::Advance->value;
        $movement['amount_minor'] = 1;
        $payload['records'][0]['obligations'][0]['confirmed_movements'][] = $movement;

        try {
            $this->restorePayload($user, $payload);
            self::fail('An out of range balance must not be restored.');
        } catch (ValidationException $exception) {
            self::assertSame(__('promises.money_range_exceeded'), $exception->errors()['file'][0]);
            self::assertSame(1, $user->financialProfiles()->count());
        }
    }

    public function test_zip_restore_rejects_mixed_currency_or_out_of_range_instalment_schedules(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Schedule restore',
            'direction' => Direction::Payable->value,
            'amount' => '100.00',
        ], 'MYR'));
        app(GenerateInstalmentSchedule::class)->handle($user, $record->obligations->firstOrFail(), GenerateInstalmentScheduleData::fromInput([
            'count' => 2,
            'frequency' => 'weekly',
            'firstDueOn' => today()->addWeek()->toDateString(),
            'payDayOfMonth' => '',
        ]));
        $payload = app(ProfileExport::class)->payload($profile, $user);
        $oversized = $payload;
        $oversized['records'][0]['obligations'][0]['instalments'][0]['amount_minor'] = PHP_INT_MAX;
        $mixedCurrency = $payload;
        $mixedCurrency['records'][0]['obligations'][0]['instalments'][0]['currency'] = 'USD';

        foreach ([[$oversized, 'money_range_exceeded'], [$mixedCurrency, 'restore_zip_invalid']] as [$invalid, $message]) {
            try {
                $this->restorePayload($user, $invalid);
                self::fail('An invalid instalment schedule must not be restored.');
            } catch (ValidationException $exception) {
                self::assertSame(__('promises.'.$message), $exception->errors()['file'][0]);
                self::assertSame(1, $user->financialProfiles()->count());
            }
        }
    }

    public function test_zip_restore_preserves_exact_quantities_and_rejects_impossible_returns(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $obligation = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Quantity counterparty',
            'direction' => Direction::Payable->value,
            'subjectType' => SubjectType::Quantity->value,
            'quantityName' => 'Books',
            'quantityTotal' => '3',
            'quantityUnit' => 'items',
        ], 'MYR'))->obligations()->firstOrFail();
        app(ReturnQuantity::class)->handle($user, $obligation, RecordQuantityReturnData::fromInput([
            'quantity' => '1',
            'returnedOn' => today($profile->timezone)->toDateString(),
        ]));
        $payload = app(ProfileExport::class)->payload($profile, $user);
        $restored = $this->restorePayload($user, $payload);
        self::assertSame('2.0000', app(OutstandingQuantity::class)->forObligation($restored->records()->firstOrFail()->obligations()->firstOrFail())['remaining']);
        $profileCount = $user->financialProfiles()->count();

        foreach (['0', '-1', '1e2', '1.00001', '1.5', '4', '100000000000000'] as $quantity) {
            $corrupt = $payload;
            $corrupt['records'][0]['obligations'][0]['confirmed_returns'][0]['quantity'] = $quantity;
            try {
                $this->restorePayload($user, $corrupt);
                self::fail('An invalid quantity return must not be restored.');
            } catch (ValidationException $exception) {
                self::assertSame(__('promises.restore_zip_invalid'), $exception->errors()['file'][0]);
                self::assertSame($profileCount, $user->financialProfiles()->count());
            }
        }
    }

    /** @param array<string, mixed> $payload */
    private function restorePayload(User $user, array $payload): FinancialProfile
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'offset-profile-export-');
        self::assertIsString($zipPath);
        $zip = new ZipArchive;
        self::assertSame(true, $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('export.json', json_encode($payload, JSON_THROW_ON_ERROR));
        $zip->close();

        try {
            return app(ImportProfileExport::class)->handle($user, ImportProfileExportData::fromInput([
                'file' => new UploadedFile($zipPath, 'offset-profile.zip', 'application/zip', UPLOAD_ERR_OK, true),
            ]));
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_zip_restore_uses_canonical_country_membership_and_preserves_independent_preferences(): void
    {
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Regional restore',
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
        ], 'MYR'));
        $payload = app(ProfileExport::class)->payload($profile, $user);
        $profileCount = $user->financialProfiles()->count();

        foreach (['IL', 'ZZ', 'my'] as $unsupportedCountry) {
            $invalid = $payload;
            $invalid['profile']['country_code'] = $unsupportedCountry;

            try {
                $this->restorePayload($user, $invalid);
                self::fail('Unsupported country accepted.');
            } catch (ValidationException $exception) {
                self::assertSame(__('promises.restore_zip_invalid'), $exception->errors()['file'][0]);
                self::assertSame($profileCount, $user->financialProfiles()->count());
            }
        }

        foreach (['XK', null] as $country) {
            $payload['profile']['country_code'] = $country;
            $restored = $this->restorePayload($user, $payload);

            self::assertSame($country, $restored->country_code);
            self::assertSame($profile->base_currency, $restored->base_currency);
            self::assertSame($profile->timezone, $restored->timezone);
        }
    }

    public function test_zip_restore_rejects_unsupported_versions_with_a_clear_error(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'bad-profile-export-');
        self::assertIsString($zipPath);
        $zip = new ZipArchive;
        self::assertSame(true, $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('export.json', '{"version":1}');
        $zip->close();

        try {
            app(ImportProfileExport::class)->handle(User::factory()->create(), ImportProfileExportData::fromInput([
                'file' => new UploadedFile($zipPath, 'unsupported.zip', 'application/zip', UPLOAD_ERR_OK, true),
            ]));
            self::fail('Unsupported export versions must be rejected.');
        } catch (ValidationException $exception) {
            self::assertSame(__('promises.restore_version_unsupported'), $exception->errors()['file'][0]);
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_zip_restore_rejects_manifest_attachments_missing_from_the_archive(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'missing-profile-file-');
        self::assertIsString($zipPath);
        $zip = new ZipArchive;
        self::assertSame(true, $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('export.json', json_encode([
            'version' => 3,
            'restorable' => true,
            'profile' => [],
            'parties' => [],
            'records' => [],
            'attachments' => [[
                'id' => '9c2d581c-7f64-4b88-8f2b-3148fba166f2',
                'link_url' => null,
                'original_name' => 'receipt.pdf',
            ]],
        ], JSON_THROW_ON_ERROR));
        $zip->close();

        try {
            app(ImportProfileExport::class)->handle(User::factory()->create(), ImportProfileExportData::fromInput([
                'file' => new UploadedFile($zipPath, 'missing-file.zip', 'application/zip', UPLOAD_ERR_OK, true),
            ]));
            self::fail('A manifest must not refer to an absent attachment entry.');
        } catch (ValidationException $exception) {
            self::assertSame(__('promises.restore_zip_invalid'), $exception->errors()['file'][0]);
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_zip_export_rejects_actual_attachment_bytes_over_the_restore_budget(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Oversized archive',
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
        ], 'MYR'));
        $disk = Storage::disk('private');
        $path = 'attachments/oversized/receipt.pdf';
        $disk->put($path, 'receipt');
        $stream = fopen($disk->path($path), 'r+b');
        self::assertIsResource($stream);
        try {
            self::assertTrue(ftruncate($stream, ProfileArchiveLimits::MAX_EXPANDED_BYTES));
        } finally {
            fclose($stream);
        }
        $record->attachments()->create([
            'profile_id' => $profile->getKey(),
            'disk_path' => $path,
            'original_name' => 'receipt.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 7,
            'category' => AttachmentCategory::Other,
            'recorded_by' => $user->getKey(),
            'created_at' => now(),
        ]);
        $this->actingAs($user);

        try {
            app(ProfileExportController::class)->zip($profile, app(ProfileExport::class));
            self::fail('An oversized archive must not be returned as a downloadable ZIP.');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
            self::assertSame(__('promises.export_zip_too_large'), $exception->getMessage());
        }
    }

    public function test_zip_restore_uses_measured_attachment_size_instead_of_manifest_metadata(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Measured attachment',
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
        ], 'MYR'));
        $path = 'attachments/source/receipt.txt';
        $bytes = 'actual evidence bytes';
        Storage::disk('private')->put($path, $bytes);
        $record->attachments()->create([
            'profile_id' => $profile->getKey(),
            'disk_path' => $path,
            'original_name' => 'receipt.txt',
            'mime' => 'text/plain',
            'size_bytes' => 1,
            'category' => AttachmentCategory::Other,
            'recorded_by' => $user->getKey(),
            'created_at' => now(),
        ]);
        $this->actingAs($user);
        $response = app(ProfileExportController::class)->zip($profile, app(ProfileExport::class));
        $restorer = User::factory()->create();
        $zipPath = $response->getFile()->getPathname();
        try {
            $restored = app(ImportProfileExport::class)->handle($restorer, ImportProfileExportData::fromInput([
                'file' => new UploadedFile($zipPath, 'measured.zip', 'application/zip', UPLOAD_ERR_OK, true),
            ]));
            $attachment = Attachment::query()->where('profile_id', $restored->getKey())->sole();
            self::assertSame(strlen($bytes), $attachment->size_bytes);
            self::assertSame($bytes, Storage::disk('private')->get($attachment->disk_path));
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_archive_budget_has_exact_manifest_byte_and_entry_boundaries(): void
    {
        $limits = new ProfileArchiveLimits;
        self::assertFalse($limits->add('export.json', ProfileArchiveLimits::MAX_MANIFEST_BYTES + 1));
        self::assertTrue($limits->add('export.json', ProfileArchiveLimits::MAX_MANIFEST_BYTES));
        self::assertTrue($limits->add('file', ProfileArchiveLimits::MAX_EXPANDED_BYTES - ProfileArchiveLimits::MAX_MANIFEST_BYTES));
        self::assertFalse($limits->add('extra', 1));

        $limits = new ProfileArchiveLimits;
        for ($index = 0; $index < ProfileArchiveLimits::MAX_ENTRIES; $index++) {
            self::assertTrue($limits->add((string) $index, 0));
        }
        self::assertFalse($limits->add('extra', 0));
    }

    public function test_zip_export_fails_when_a_stored_attachment_file_is_missing(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Missing attachment',
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
        ], (string) $profile->base_currency));
        $record->attachments()->create([
            'profile_id' => $profile->getKey(),
            'disk_path' => 'attachments/missing/receipt.pdf',
            'link_url' => null,
            'original_name' => 'receipt.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 20,
            'category' => AttachmentCategory::Other,
            'recorded_by' => $user->getKey(),
            'created_at' => now(),
        ]);
        $this->actingAs($user);

        try {
            app(ProfileExportController::class)->zip($profile, app(ProfileExport::class));
            self::fail('ZIP export must not silently omit a stored attachment.');
        } catch (RuntimeException $exception) {
            self::assertSame('A stored attachment is missing from private storage.', $exception->getMessage());
        }
    }

    public function test_failed_restore_removes_written_files_immediately_and_reconciles_intents(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();
        $profile = $user->financialProfiles()->firstOrFail();
        $record = app(CreatePromise::class)->handle($user, $profile, CreatePromiseData::fromInput([
            'partyName' => 'Corrupt second file',
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
        ], (string) $profile->base_currency));
        foreach ([['first.txt', 'good-file-one'], ['second.txt', 'good-file-two']] as $index => [$name, $bytes]) {
            $path = 'attachments/source/'.$name;
            Storage::disk('private')->put($path, $bytes);
            $record->attachments()->create([
                'profile_id' => $profile->getKey(),
                'disk_path' => $path,
                'link_url' => null,
                'original_name' => $name,
                'mime' => 'text/plain',
                'size_bytes' => strlen($bytes),
                'category' => AttachmentCategory::Other,
                'recorded_by' => $user->getKey(),
                'created_at' => now()->addSeconds($index),
            ]);
        }

        $response = $this->actingAs($user)->get(route('profile.exports.zip', $profile));
        $response->assertOk();
        self::assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $archivePath = $response->baseResponse->getFile()->getPathname();
        $archiveBytes = file_get_contents($archivePath);
        self::assertIsString($archiveBytes);
        @unlink($archivePath);

        $sourcePath = tempnam(sys_get_temp_dir(), 'promise-restore-source-');
        self::assertIsString($sourcePath);
        self::assertNotFalse(file_put_contents($sourcePath, $archiveBytes));
        $source = new ZipArchive;
        self::assertSame(true, $source->open($sourcePath));
        $rebuiltPath = tempnam(sys_get_temp_dir(), 'promise-corrupt-restore-');
        self::assertIsString($rebuiltPath);
        $rebuilt = new ZipArchive;
        self::assertSame(true, $rebuilt->open($rebuiltPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        for ($index = 0; $index < $source->numFiles; $index++) {
            $stat = $source->statIndex($index);
            self::assertIsArray($stat);
            $rebuilt->setCompressionName($stat['name'], ZipArchive::CM_STORE);
            self::assertTrue($rebuilt->addFromString($stat['name'], (string) $source->getFromIndex($index)));
        }
        self::assertTrue($rebuilt->close());
        $source->close();
        @unlink($sourcePath);
        $rebuiltBytes = (string) file_get_contents($rebuiltPath);
        @unlink($rebuiltPath);
        $offset = strpos($rebuiltBytes, 'good-file-two');
        self::assertIsInt($offset);
        $rebuiltBytes[$offset] = 'X';

        try {
            app(ImportProfileExport::class)->handle($user, ImportProfileExportData::fromInput([
                'file' => UploadedFile::fake()->createWithContent('ipromise-profile.zip', $rebuiltBytes),
            ]));
            self::fail('A corrupted second attachment must reject the restore.');
        } catch (ValidationException) {
        }

        self::assertSame(1, FinancialProfile::query()->count());
        $remaining = array_values(array_filter(
            Storage::disk('private')->files('attachments'),
            static fn (string $path): bool => ! str_starts_with($path, 'attachments/source/'),
        ));
        self::assertSame([], $remaining);

        $markers = Storage::disk('private')->files(EvidenceUploadIntent::DIRECTORY);
        self::assertNotSame([], $markers);
        self::assertTrue(Storage::disk('private')->exists('attachments/source/first.txt'));
        self::assertTrue(Storage::disk('private')->exists('attachments/source/second.txt'));
    }
}

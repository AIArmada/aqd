<?php

namespace Tests\Feature\Records;

use App\Features\Aqd\Actions\Data\CreateRecordData;
use App\Features\Aqd\Actions\Data\CreateRecordShareData;
use App\Features\Aqd\Actions\Data\RecordGuarantorData;
use App\Features\Aqd\Actions\Records\AddRecordGuarantor;
use App\Features\Aqd\Actions\Records\CreateRecord;
use App\Features\Aqd\Actions\Records\RemoveRecordGuarantor;
use App\Features\Aqd\Actions\Shares\CreateRecordShare;
use App\Features\Aqd\Domain\Enums\Direction;
use App\Features\Aqd\Domain\Enums\MemberRole;
use App\Features\Aqd\Domain\Enums\PartyKind;
use App\Features\Aqd\Domain\Enums\PartyRole;
use App\Features\Aqd\Domain\Enums\PartyStatus;
use App\Features\Aqd\Models\ProfileMember;
use App\Features\Aqd\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuarantorTest extends TestCase
{
    use RefreshDatabase;

    public function test_guarantors_can_be_added_removed_and_are_shown_on_a_public_share(): void
    {
        $owner = User::factory()->create();
        $profile = $owner->financialProfiles()->firstOrFail();
        $record = app(CreateRecord::class)->handle($owner, $profile, CreateRecordData::fromInput([
            'partyName' => 'Primary counterparty',
            'visibility' => 'shared',
            'direction' => Direction::Payable->value,
            'amount' => '45.00',
        ], (string) $profile->base_currency));
        $existingParty = $profile->parties()->create([
            'kind' => PartyKind::Individual,
            'display_name' => 'Existing guarantor',
            'status' => PartyStatus::Active,
        ]);
        $addGuarantor = app(AddRecordGuarantor::class);
        $newLink = $addGuarantor->handle($owner, $record, RecordGuarantorData::fromInput(['partyName' => 'New guarantor']));
        $existingLink = $addGuarantor->handle($owner, $record, RecordGuarantorData::fromInput(['partyId' => $existingParty->getKey()]));

        self::assertSame(PartyRole::Guarantor, $newLink->role);
        self::assertFalse($newLink->is_primary);
        self::assertSame('New guarantor', $newLink->party->display_name);
        self::assertSame($existingParty->getKey(), $existingLink->party_id);
        $this->assertDatabaseHas('activity_entries', ['action' => 'record_guarantor_added', 'subject_id' => $newLink->getKey()]);

        $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $record->counterparties()->firstOrFail()->getKey()]));
        $this->get(route('shares.show', ['token' => $share['token']]))
            ->assertOk()
            ->assertSee('New guarantor')
            ->assertSee('Existing guarantor');

        app(RemoveRecordGuarantor::class)->handle($owner, $newLink);
        $this->assertDatabaseMissing('record_parties', ['id' => $newLink->getKey()]);
        $this->assertDatabaseHas('activity_entries', ['action' => 'record_guarantor_removed', 'subject_id' => $newLink->getKey()]);
    }

    public function test_viewer_cannot_add_a_guarantor(): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $profile = $owner->financialProfiles()->firstOrFail();
        $record = app(CreateRecord::class)->handle($owner, $profile, CreateRecordData::fromInput([
            'partyName' => 'Protected record',
            'visibility' => 'shared',
            'direction' => Direction::Payable->value,
            'amount' => '10.00',
        ], (string) $profile->base_currency));
        ProfileMember::query()->forceCreate([
            'profile_id' => $profile->getKey(),
            'user_id' => $viewer->getKey(),
            'role' => MemberRole::Viewer,
            'accepted_at' => now(),
            'revoked_at' => null,
        ]);

        $this->expectException(AuthorizationException::class);
        app(AddRecordGuarantor::class)->handle($viewer, $record, RecordGuarantorData::fromInput(['partyName' => 'Not allowed']));
    }
}

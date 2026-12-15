<?php

use App\Features\PromiseTracker\Actions\Parties\AddPartyContact;
use App\Features\PromiseTracker\Actions\Parties\AddPartyRelationship;
use App\Features\PromiseTracker\Actions\Parties\AddPaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\ArchiveParty;
use App\Features\PromiseTracker\Actions\Parties\AttestPaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\Data\PartyContactData;
use App\Features\PromiseTracker\Actions\Parties\Data\PartyRelationshipData;
use App\Features\PromiseTracker\Actions\Parties\Data\PaymentDestinationData;
use App\Features\PromiseTracker\Actions\Parties\RemovePartyContact;
use App\Features\PromiseTracker\Actions\Parties\RemovePartyRelationship;
use App\Features\PromiseTracker\Actions\Parties\RemovePaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\RestoreParty;
use App\Features\PromiseTracker\Actions\Parties\RevealPaymentDestination;
use App\Features\PromiseTracker\Actions\Parties\SetPrimaryContact;
use App\Features\PromiseTracker\Actions\Profiles\RemoveMember;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\PartyKind;
use App\Features\PromiseTracker\Domain\Enums\PartyRelationshipKind;
use App\Features\PromiseTracker\Domain\Enums\PartyStatus;
use App\Features\PromiseTracker\Domain\Enums\PaymentDestinationKind;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

pest()->use(DatabaseMigrations::class);

test('party operations serialize with workspace revocation and never reveal removed destinations', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $member = ProfileMember::factory()->create([
        'profile_id' => $profile->getKey(),
        'user_id' => $editor->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
        'revoked_at' => null,
    ]);
    $party = $profile->parties()->create(['kind' => PartyKind::Individual, 'display_name' => 'First person', 'status' => PartyStatus::Active]);
    $other = $profile->parties()->create(['kind' => PartyKind::Individual, 'display_name' => 'Second person', 'status' => PartyStatus::Active]);
    $third = $profile->parties()->create(['kind' => PartyKind::Individual, 'display_name' => 'Third person', 'status' => PartyStatus::Active]);
    $contactData = PartyContactData::fromInput(['label' => 'Phone', 'value' => '0000', 'isPrimary' => false]);
    $destinationData = PaymentDestinationData::fromInput(['kind' => PaymentDestinationKind::BankAccount->value, 'label' => 'Bank', 'details' => 'Account details']);
    $relationshipData = PartyRelationshipData::fromInput(['toPartyId' => $other->getKey(), 'kind' => PartyRelationshipKind::Other->value]);
    $contact = app(AddPartyContact::class)->handle($owner, $party, $contactData);
    $destination = app(AddPaymentDestination::class)->handle($owner, $party, $destinationData);
    $relationship = app(AddPartyRelationship::class)->handle($owner, $party, $relationshipData);
    $writes = [
        'contact' => fn () => app(AddPartyContact::class)->handle($editor, $party, $contactData),
        'primary' => fn () => app(SetPrimaryContact::class)->handle($editor, $contact),
        'remove contact' => fn () => app(RemovePartyContact::class)->handle($editor, $contact),
        'destination' => fn () => app(AddPaymentDestination::class)->handle($editor, $party, $destinationData),
        'attest' => fn () => app(AttestPaymentDestination::class)->handle($editor, $destination),
        'reveal' => fn () => app(RevealPaymentDestination::class)->handle($editor, $destination),
        'remove destination' => fn () => app(RemovePaymentDestination::class)->handle($editor, $destination),
        'relationship' => fn () => app(AddPartyRelationship::class)->handle($editor, $party, PartyRelationshipData::fromInput(['toPartyId' => $third->getKey(), 'kind' => PartyRelationshipKind::Other->value])),
        'remove relationship' => fn () => app(RemovePartyRelationship::class)->handle($editor, $relationship),
        'archive' => fn () => app(ArchiveParty::class)->handle($editor, $party),
        'restore' => fn () => app(RestoreParty::class)->handle($editor, $party),
    ];

    config(['database.connections.party_writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('party_writer');

    try {
        $writer->transaction(function () use ($writer, $profile, $writes): void {
            $writer->table('financial_profiles')->where('id', $profile->getKey())->lock('for no key update')->first();

            foreach ($writes as $name => $write) {
                try {
                    DB::transaction(function () use ($write): void {
                        DB::statement("SET LOCAL lock_timeout = '200ms'");
                        $write();
                    });
                    $this->fail('Workspace lock was bypassed by '.$name);
                } catch (QueryException $exception) {
                    expect((string) $exception->getCode())->toBe('55P03');
                }
            }
        });

        app(RemoveMember::class)->handle($owner, $member);
        foreach ($writes as $write) {
            expect($write)->toThrow(AuthorizationException::class);
        }

        expect($party->contacts()->count())->toBe(1)
            ->and($party->paymentDestinations()->count())->toBe(1)
            ->and($party->relationshipsFrom()->count())->toBe(1)
            ->and($party->refresh()->status)->toBe(PartyStatus::Active)
            ->and(app(RevealPaymentDestination::class)->handle($owner, $destination))->toBe('Account details');

        app(RemovePaymentDestination::class)->handle($owner, $destination);
        expect(fn () => app(RevealPaymentDestination::class)->handle($owner, $destination))->toThrow(ModelNotFoundException::class);
    } finally {
        DB::purge('party_writer');
    }
});

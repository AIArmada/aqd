<?php

use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\EntryPoints\Livewire\Parties\Show;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyPrivateNote;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

pest()->use(RefreshDatabase::class);

test('private relationship notes are isolated even from workspace owners and exportable after departure', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $party = Party::factory()->create(['profile_id' => $profile->getKey(), 'display_name' => 'Shared person']);
    $member = ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer,
        'accepted_at' => now(),
    ]);

    $this->actingAs($viewer);
    $component = Livewire::test(Show::class, ['profile' => $profile, 'party' => $party])
        ->set('privateNote', 'Only the viewer knows this')
        ->call('savePrivateNote')
        ->assertHasNoErrors()
        ->assertSet('privateNoteSaved', true);
    $note = PartyPrivateNote::query()->where('user_id', $viewer->getKey())->sole();
    expect($note->note)->toBe('Only the viewer knows this')
        ->and(DB::table('party_private_notes')->where('id', $note->getKey())->value('note'))->not->toContain('Only the viewer knows this');

    $this->actingAs($owner)->get(route('people.show', [$profile, $party]))->assertOk()->assertDontSee('Only the viewer knows this');
    Livewire::test(Show::class, ['profile' => $profile, 'party' => $party])
        ->assertSet('privateNote', '')
        ->set('privateNote', 'Owner personal note')
        ->call('savePrivateNote')
        ->assertHasNoErrors();
    $this->withSession(['auth.password_confirmed_at' => time()])->get(route('private-notes.export'))
        ->assertOk()->assertJsonCount(1, 'notes')->assertJsonPath('notes.0.note', 'Owner personal note');

    $this->actingAs($viewer);
    $component->set('privateNote', 'Changed after revocation');
    $member->forceFill(['revoked_at' => now()])->save();
    $component->call('savePrivateNote')->assertForbidden();
    $this->get(route('private-notes.export'))->assertOk()->assertJsonCount(1, 'notes')
        ->assertJsonPath('notes.0.party_label', 'Shared person')
        ->assertJsonPath('notes.0.note', 'Only the viewer knows this');
});

test('clearing a private note removes only the current account note', function () {
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $party = Party::factory()->create(['profile_id' => $profile->getKey()]);
    $note = PartyPrivateNote::factory()->create(['party_id' => $party->getKey(), 'user_id' => $owner->getKey()]);
    $other = User::factory()->create();
    $otherNote = PartyPrivateNote::factory()->create(['party_id' => $party->getKey(), 'user_id' => $other->getKey()]);

    $this->actingAs($owner);
    Livewire::test(Show::class, ['profile' => $profile, 'party' => $party])
        ->set('privateNote', str_repeat('x', 4001))->call('savePrivateNote')->assertHasErrors('privateNote')
        ->set('privateNote', '')->call('savePrivateNote')->assertHasNoErrors();

    expect($note->fresh())->toBeNull()->and($otherNote->fresh())->not->toBeNull();
    $this->get(route('private-notes.export'))->assertRedirect(route('password.confirm'));
});

test('deleting a workspace owner preserves another account private relationship note', function () {
    $owner = User::factory()->create();
    $party = Party::factory()->create(['profile_id' => $owner->financialProfiles()->firstOrFail()->getKey()]);
    $other = User::factory()->create();
    $note = PartyPrivateNote::factory()->create(['party_id' => $party->getKey(), 'user_id' => $other->getKey()]);
    $this->actingAs($owner);
    Livewire::test('pages::settings.delete-user-modal')->set('password', 'password')->call('deleteUser')->assertHasNoErrors();

    expect($owner->fresh())->toBeNull()
        ->and($party->fresh())->toBeNull()
        ->and($note->fresh())->not->toBeNull()
        ->and($note->fresh()->party_id)->toBeNull()
        ->and($note->fresh()->note)->toBe($note->note);
    $this->actingAs($other)->withSession(['auth.password_confirmed_at' => time()])->get(route('private-notes.index'))
        ->assertOk()->assertSee($note->note)->assertSee(__('app.private_note_detached'));
    $this->get(route('private-notes.export'))->assertOk()->assertJsonPath('notes.0.party_id', null);
});

test('only note authors can manage their notes independently of current workspace access', function () {
    $owner = User::factory()->create();
    $author = User::factory()->create();
    $party = Party::factory()->create(['profile_id' => $owner->financialProfiles()->firstOrFail()->getKey()]);
    $note = PartyPrivateNote::factory()->create(['party_id' => $party->getKey(), 'user_id' => $author->getKey(), 'note' => 'Author-only note']);
    $other = PartyPrivateNote::factory()->create(['party_id' => $party->getKey(), 'user_id' => $owner->getKey(), 'note' => 'Other account secret']);

    $this->actingAs($author)->get(route('private-notes.index'))->assertRedirect(route('password.confirm'));
    $this->withSession(['auth.password_confirmed_at' => time()])->get(route('private-notes.index'))
        ->assertOk()->assertSee('Author-only note')->assertDontSee('Other account secret');

    $this->patch(route('private-notes.update', $other->getKey()), ['note' => 'Forged'])->assertNotFound();
    $this->patch(route('private-notes.update', $note->getKey()), [])->assertSessionHasErrors('note');
    expect($note->fresh()->note)->toBe('Author-only note');
    $this->patch(route('private-notes.update', $note->getKey()), ['note' => 'Updated after departure'])
        ->assertRedirect(route('private-notes.index'));
    expect($note->fresh()->note)->toBe('Updated after departure')
        ->and($other->fresh()->note)->toBe('Other account secret');

    $this->patch(route('private-notes.update', $note->getKey()), ['note' => ''])
        ->assertRedirect(route('private-notes.index'));
    expect($note->fresh())->toBeNull()->and($other->fresh())->not->toBeNull();
});

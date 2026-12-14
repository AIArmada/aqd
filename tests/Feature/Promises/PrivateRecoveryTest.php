<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Profiles\RemoveMember;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Models\ActivityEntry;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\BudgetPeriod;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportBatch;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\PartyRelationship;
use App\Features\PromiseTracker\Models\PlanAllocation;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\Reminder;
use App\Features\PromiseTracker\Models\RepaymentPlan;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

pest()->use(RefreshDatabase::class);

test('departed members can recover only their private data without regaining workspace access', function () {
    Storage::fake('private');
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $outsider = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $membership = ProfileMember::query()->forceCreate([
        'profile_id' => $profile->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
    ]);
    $make = fn (User $creator, string $name, RecordVisibility $visibility, string $amount) => app(CreatePromise::class)->handle($creator, $profile, CreatePromiseData::fromInput([
        'partyName' => $name,
        'direction' => Direction::Payable->value,
        'amount' => $amount,
        'visibility' => $visibility->value,
    ], 'MYR'));
    $mine = $make($member, 'My private person', RecordVisibility::Private, '12.34');
    $make($owner, 'Owner private secret', RecordVisibility::Private, '500.00');
    $make($member, 'Shared workspace secret', RecordVisibility::Shared, '400.00');
    $party = Party::factory()->create([
        'profile_id' => $profile->getKey(),
        'private_owner_id' => $member->getKey(),
        'display_name' => 'Unlinked private contact',
    ]);
    PartyContact::factory()->create(['party_id' => $party->getKey(), 'value' => 'private-contact@example.test']);
    $reminder = Reminder::factory()->create([
        'obligation_id' => $mine->obligations()->firstOrFail()->getKey(),
        'created_by' => $member->getKey(),
    ]);
    $attachment = Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_type' => $mine->getMorphClass(),
        'attachable_id' => $mine->getKey(),
        'recorded_by' => $member->getKey(),
        'original_name' => 'private.txt',
        'disk_path' => 'private-recovery/test.txt',
        'link_url' => null,
    ]);
    Storage::disk('private')->put($attachment->disk_path, 'private evidence');
    Attachment::factory()->create([
        'profile_id' => $profile->getKey(),
        'attachable_type' => $profile->getMorphClass(),
        'attachable_id' => $profile->getKey(),
        'recorded_by' => $owner->getKey(),
        'original_name' => 'workspace-secret.txt',
        'link_url' => 'https://example.test/shared-secret',
    ]);

    $url = route('private-recovery.download', $membership->getKey());
    $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()])->get($url)->assertNotFound();
    app(RemoveMember::class)->handle($owner, $membership);
    $this->actingAs($owner)->get($url)->assertNotFound();
    $this->actingAs($outsider)->get($url)->assertNotFound();
    $this->actingAs($member)->get(route('profile.exports.zip', $profile))->assertNotFound();
    $this->get(route('promises.show', [$profile, $mine]))->assertNotFound();
    $this->get(route('private-recovery.index'))->assertOk()->assertSee($url);

    $response = $this->get($url)->assertOk()->assertDownload('ipromise-private-recovery.zip')->assertHeader('Content-Type', 'application/zip');
    expect($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class);
    $path = $response->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    try {
        $json = $zip->getFromName('export.json');
        expect($json)->toBeString();
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        expect($data['restorable'])->toBeFalse()
            ->and($data['recovery_scope'])->toBe('departed_creator')
            ->and(array_column($data['records'], 'id'))->toBe([$mine->getKey()])
            ->and($data['totals']['to_pay'])->toBe(['MYR' => 1234])
            ->and($data['records'][0]['obligations'][0]['reminders'][0]['id'])->toBe($reminder->getKey())
            ->and($data['attachments'][0]['url'])->toBeNull()
            ->and($zip->getFromName('files/'.$attachment->getKey().'/private.txt'))->toBe('private evidence')
            ->and($json)->toContain('private-contact@example.test')
            ->not->toContain('Owner private secret')
            ->not->toContain('Shared workspace secret')
            ->not->toContain('workspace-secret.txt')
            ->not->toContain('member_removed');
    } finally {
        $zip->close();
        unlink($path);
    }

    $membership->forceFill(['revoked_at' => null])->save();
    $this->get($url)->assertNotFound();
});

test('private recovery requires fresh password confirmation', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('private-recovery.index'))->assertRedirect(route('password.confirm'));
});

test('confirmed recovery moves the complete private graph without copying ledger identities or restoring membership', function () {
    Storage::fake('private');
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $source = $owner->financialProfiles()->firstOrFail();
    $membership = ProfileMember::query()->forceCreate([
        'profile_id' => $source->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
    ]);
    $make = fn (string $name, RecordVisibility $visibility) => app(CreatePromise::class)->handle($member, $source, CreatePromiseData::fromInput([
        'partyName' => $name,
        'direction' => Direction::Payable->value,
        'amount' => '12.34',
        'visibility' => $visibility->value,
    ], 'MYR'));
    $private = $make('Recovered person', RecordVisibility::Private);
    $shared = $make('Shared person', RecordVisibility::Shared);
    $obligation = $private->obligations()->firstOrFail();
    $movement = $obligation->moneyMovements()->firstOrFail();
    $party = $private->partyLinks()->firstOrFail()->party;
    $contact = PartyContact::factory()->create(['party_id' => $party->getKey(), 'created_by' => $member->getKey()]);
    $otherParty = Party::factory()->create(['profile_id' => $source->getKey(), 'private_owner_id' => $member->getKey()]);
    $relationship = PartyRelationship::factory()->create([
        'profile_id' => $source->getKey(),
        'from_party_id' => $party->getKey(),
        'to_party_id' => $otherParty->getKey(),
        'created_by' => $member->getKey(),
    ]);
    $reminder = Reminder::factory()->create(['obligation_id' => $obligation->getKey(), 'created_by' => $member->getKey()]);
    $attachment = Attachment::factory()->create([
        'profile_id' => $source->getKey(),
        'attachable_type' => $private->getMorphClass(),
        'attachable_id' => $private->getKey(),
        'recorded_by' => $member->getKey(),
        'original_name' => 'receipt.txt',
        'disk_path' => 'private-recovery/receipt.txt',
        'link_url' => null,
    ]);
    Storage::disk('private')->put($attachment->disk_path, 'original receipt');
    $activity = ActivityEntry::query()->where('profile_id', $source->getKey())->where('subject_id', $private->getKey())->where('action', 'promise_created')->firstOrFail();
    $originalActivity = $activity->after;
    $share = RecordShare::factory()->create(['record_id' => $private->getKey(), 'created_by' => $member->getKey()]);
    $url = route('private-recovery.transfer', $membership->getKey());
    $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()])->post($url, ['confirm' => '1'])->assertNotFound();
    app(RemoveMember::class)->handle($owner, $membership);
    $this->actingAs($owner)->post($url, ['confirm' => '1'])->assertNotFound();
    $this->actingAs($member)->post($url)->assertSessionHasErrors('confirm');

    $response = $this->post($url, ['confirm' => '1']);
    $destination = $member->financialProfiles()->whereKey($private->fresh()->profile_id)->firstOrFail();
    $response->assertRedirect(route('today.index', $destination));
    expect($destination->getKey())->not->toBe($source->getKey())
        ->and($destination->base_currency)->toBe($source->base_currency)
        ->and($destination->timezone)->toBe($source->timezone)
        ->and($destination->members()->count())->toBe(1)
        ->and($destination->members()->firstOrFail()->role)->toBe(MemberRole::Owner)
        ->and($destination->records()->count())->toBe(1)
        ->and($shared->fresh()->profile_id)->toBe($source->getKey())
        ->and($membership->fresh()->revoked_at)->not->toBeNull()
        ->and($private->fresh()->visibility)->toBe(RecordVisibility::Private)
        ->and($obligation->fresh()->record_id)->toBe($private->getKey())
        ->and($movement->fresh()->obligation_id)->toBe($obligation->getKey())
        ->and($movement->fresh()->amount_minor)->toBe(1234)
        ->and($party->fresh()->profile_id)->toBe($destination->getKey())
        ->and($otherParty->fresh()->profile_id)->toBe($destination->getKey())
        ->and($contact->fresh()->party_id)->toBe($party->getKey())
        ->and($relationship->fresh()->profile_id)->toBe($destination->getKey())
        ->and($reminder->fresh()->obligation_id)->toBe($obligation->getKey())
        ->and($attachment->fresh()->profile_id)->toBe($destination->getKey())
        ->and(Storage::disk('private')->get($attachment->disk_path))->toBe('original receipt')
        ->and($activity->fresh()->profile_id)->toBe($destination->getKey())
        ->and($activity->fresh()->after)->toBe($originalActivity)
        ->and($share->fresh()->revoked_at)->not->toBeNull();
    $this->get(route('promises.show', [$destination, $private]))->assertOk();
    $this->get(route('promises.show', [$source, $private]))->assertNotFound();
    $this->post($url, ['confirm' => '1'])->assertSessionHasErrors('recovery');
    $this->actingAs($owner)->get(route('promises.show', [$destination, $private]))->assertNotFound();
    expect($member->financialProfiles()->count())->toBe(2);
});

test('editable recovery rejects external dependencies atomically', function (string $dependency) {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $source = $owner->financialProfiles()->firstOrFail();
    $membership = ProfileMember::query()->forceCreate([
        'profile_id' => $source->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
        'accepted_at' => now(),
    ]);
    $private = app(CreatePromise::class)->handle($member, $source, CreatePromiseData::fromInput([
        'partyName' => 'Private recovery',
        'direction' => Direction::Payable->value,
        'amount' => '12.34',
        'visibility' => RecordVisibility::Private->value,
    ], 'MYR'));
    $obligation = $private->obligations()->firstOrFail();
    $movement = $obligation->moneyMovements()->firstOrFail();

    if ($dependency === 'plan') {
        $period = BudgetPeriod::factory()->create(['profile_id' => $source->getKey()]);
        $plan = RepaymentPlan::factory()->create(['budget_period_id' => $period->getKey()]);
        PlanAllocation::factory()->create(['repayment_plan_id' => $plan->getKey(), 'obligation_id' => $obligation->getKey()]);
    } elseif ($dependency === 'import') {
        $batch = ImportBatch::factory()->create(['profile_id' => $source->getKey()]);
        ImportRow::factory()->create(['import_batch_id' => $batch->getKey(), 'matched_movement_id' => $movement->getKey()]);
    } elseif ($dependency === 'offset') {
        $shared = app(CreatePromise::class)->handle($owner, $source, CreatePromiseData::fromInput([
            'partyName' => 'Shared recovery',
            'direction' => Direction::Receivable->value,
            'amount' => '12.34',
            'visibility' => RecordVisibility::Shared->value,
        ], 'MYR'));
        $left = MoneyMovement::factory()->create(['obligation_id' => $obligation->getKey(), 'recorded_by' => $member->getKey(), 'entry' => MoneyEntry::Offset]);
        $right = MoneyMovement::factory()->create(['obligation_id' => $shared->obligations()->firstOrFail()->getKey(), 'recorded_by' => $owner->getKey(), 'entry' => MoneyEntry::Offset, 'linked_movement_id' => $left->getKey()]);
        $left->forceFill(['linked_movement_id' => $right->getKey()])->save();
    } else {
        RecordShare::factory()->create(['record_id' => $private->getKey(), 'created_by' => $owner->getKey()]);
    }

    app(RemoveMember::class)->handle($owner, $membership);
    $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('private-recovery.transfer', $membership->getKey()), ['confirm' => '1'])->assertSessionHasErrors('recovery');
    expect($private->fresh()->profile_id)->toBe($source->getKey())
        ->and($member->financialProfiles()->count())->toBe(1)
        ->and(FinancialProfile::query()->count())->toBe(2);
})->with(['plan', 'import', 'offset', 'share']);

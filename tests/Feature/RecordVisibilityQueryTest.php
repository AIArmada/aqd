<?php

use App\Features\PromiseTracker\Domain\Enums\MemberRole;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->use(RefreshDatabase::class);

test('record ID filtering fails closed for empty or malformed UUID lists', function () {
    $user = User::factory()->create();
    $record = Record::factory()->create(['profile_id' => $user->financialProfiles()->firstOrFail()->getKey()]);
    $other = User::factory()->create();
    $hidden = Record::factory()->create(['profile_id' => $other->financialProfiles()->firstOrFail()->getKey()]);
    $query = app(RecordVisibilityQuery::class);
    $visible = $query->forUser(Record::query(), $user);

    expect($query->withinIds(clone $visible, [])->pluck('id')->all())->toBe([])
        ->and($query->withinIds(clone $visible, ['not-a-uuid'])->pluck('id')->all())->toBe([])
        ->and($query->withinIds(clone $visible, [$record->getKey(), 'not-a-uuid'])->pluck('id')->all())->toBe([])
        ->and($query->withinIds(clone $visible, [$record->getKey(), $hidden->getKey()])->pluck('id')->all())->toBe([$record->getKey()]);
});

test('archiving a workspace immediately removes direct role and record access for owners and members', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::factory()->create([
        'profile_id' => $profile->getKey(),
        'user_id' => $member->getKey(),
        'role' => MemberRole::Editor,
    ]);
    $record = Record::factory()->create(['profile_id' => $profile->getKey()]);
    $access = app(ProfileAccess::class);
    $visibility = app(RecordVisibilityQuery::class);

    expect($access->role($owner, $profile))->toBe(MemberRole::Owner)
        ->and($access->role($member, $profile))->toBe(MemberRole::Editor)
        ->and($member->can('view', $record))->toBeTrue();

    $profile->fresh()->update(['is_archived' => true]);

    foreach ([$owner, $member] as $user) {
        expect($access->role($user, $profile))->toBeNull()
            ->and($access->accessibleProfiles($user)->whereKey($profile->getKey())->exists())->toBeFalse()
            ->and($visibility->forProfile($profile, $user)->exists())->toBeFalse()
            ->and($user->can('view', $record))->toBeFalse()
            ->and($user->can('update', $record))->toBeFalse();
    }

    $profile->fresh()->update(['is_archived' => false]);

    expect($access->role($member, $profile))->toBe(MemberRole::Editor)
        ->and($visibility->forProfile($profile, $member)->whereKey($record->getKey())->exists())->toBeTrue();
});

test('an owner membership row cannot impersonate the actual workspace owner', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    ProfileMember::factory()->create([
        'profile_id' => $profile->getKey(),
        'user_id' => $other->getKey(),
        'role' => MemberRole::Owner,
    ]);
    $record = Record::factory()->create(['profile_id' => $profile->getKey()]);
    $access = app(ProfileAccess::class);

    expect($access->role($other, $profile))->toBeNull()
        ->and($access->accessibleProfiles($other)->whereKey($profile->getKey())->exists())->toBeFalse()
        ->and($other->can('view', $record))->toBeFalse()
        ->and($owner->can('view', $record))->toBeTrue();
});

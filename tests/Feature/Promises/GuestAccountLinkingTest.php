<?php

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Data\LinkShareAccountData;
use App\Features\PromiseTracker\Actions\Data\ShareProposalResponseData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Actions\Proposals\CreateRecordProposal;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Actions\Shares\LinkShareAccount;
use App\Features\PromiseTracker\Actions\Shares\RequestShareVerification;
use App\Features\PromiseTracker\Actions\Shares\RespondToShareProposal;
use App\Features\PromiseTracker\Actions\Shares\RevokeRecordShare;
use App\Features\PromiseTracker\Actions\Shares\UnlinkShareAccount;
use App\Features\PromiseTracker\Actions\Shares\VerifyShareVerification;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\RecordShareAccountLink;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ShareVerificationCode;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

/** @return array{0: Record, 1: RecordShare, 2: User} */
function glSetup(string $email = 'guest@example.test'): array
{
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $record = app(CreatePromise::class)->handle($owner, $profile, CreatePromiseData::fromInput([
        'partyName' => 'GlGuest',
        'direction' => Direction::Payable->value,
        'amount' => '250.00',
        'visibility' => 'shared',
        'dueOn' => today($profile->timezone)->addDays(15)->toDateString(),
    ], 'MYR'));
    $party = $record->counterparties()->firstOrFail();
    PartyContact::query()->create([
        'party_id' => $party->getKey(),
        'label' => 'email',
        'value' => $email,
        'is_primary' => true,
        'created_by' => $owner->getKey(),
    ]);
    $share = app(CreateRecordShare::class)->handle($owner, $record, CreateRecordShareData::fromInput(['recipientPartyId' => $party->getKey()]))['share'];
    $guest = User::factory()->create(['email' => $email]);

    return [$record, $share->fresh(), $guest];
}

function glPauseProposal(User $owner, Record $record): RecordProposal
{
    return app(CreateRecordProposal::class)->handle($owner, $record->obligations()->sole(), CreateRecordProposalData::fromInput([
        'kind' => 'pause',
        'send' => true,
        'expiresInDays' => 14,
    ]));
}

function glRequestCode(RecordShare $share): string
{
    Notification::fake();
    app(RequestShareVerification::class)->handle($share);
    $found = null;
    $walk = static function (mixed $value) use (&$walk, &$found): void {
        if ($found !== null) {
            return;
        }
        if ($value instanceof ShareVerificationCode) {
            $found = $value->code;

            return;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $walk($item);
            }
        }
    };
    $walk(Notification::sentNotifications());
    expect(is_string($found))->toBeTrue();

    return $found;
}

test('verified guest account links explicitly and can respond without a session OTP grant', function () {
    [$record, $share, $guest] = glSetup();
    $owner = User::query()->whereKey($record->created_by)->firstOrFail();
    $proposal = glPauseProposal($owner, $record);

    $link = app(LinkShareAccount::class)->handle($guest, $share, LinkShareAccountData::fromInput(['consent' => '1']));

    expect($link->revoked_at)->toBeNull()
        ->and($link->email_snapshot)->toBe('guest@example.test')
        ->and($record->profile->members()->where('user_id', $guest->getKey())->exists())->toBeFalse();

    // No OTP session grant exists in this process; the linked, signed-in
    // account alone carries the response authority for this share.
    $this->actingAs($guest);
    app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'GlGuest']), 'accept');

    expect($proposal->fresh()->status)->toBe(ProposalStatus::Accepted)
        ->and($record->obligations()->sole()->fresh()->status)->toBe(ObligationStatus::Paused);
});

test('linking rejects different accounts, unverified emails and missing consent', function () {
    [, $share, $guest] = glSetup();
    $other = User::factory()->create(['email' => 'other@example.test']);
    $unverified = User::factory()->unverified()->create(['email' => 'unverified@example.test']);

    expect(fn () => app(LinkShareAccount::class)->handle($other, $share, LinkShareAccountData::fromInput(['consent' => '1'])))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(LinkShareAccount::class)->handle($unverified, $share, LinkShareAccountData::fromInput(['consent' => '1'])))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(LinkShareAccount::class)->handle($guest, $share, LinkShareAccountData::fromInput([])))
        ->toThrow(ValidationException::class);

    expect(RecordShareAccountLink::query()->count())->toBe(0);
});

test('unlinking and share revocation end linked authority', function () {
    [$record, $share, $guest] = glSetup();
    $owner = User::query()->whereKey($record->created_by)->firstOrFail();
    $proposal = glPauseProposal($owner, $record);
    app(LinkShareAccount::class)->handle($guest, $share, LinkShareAccountData::fromInput(['consent' => '1']));

    app(UnlinkShareAccount::class)->handle($guest, $share);
    $this->actingAs($guest);
    expect(fn () => app(RespondToShareProposal::class)->handle($share, $proposal, ShareProposalResponseData::fromInput(['name' => 'GlGuest']), 'accept'))
        ->toThrow(ValidationException::class);

    app(LinkShareAccount::class)->handle($guest, $share, LinkShareAccountData::fromInput(['consent' => '1']));
    app(RevokeRecordShare::class)->handle($owner, $share);

    expect(RecordShareAccountLink::query()->sole()->revoked_at)->not->toBeNull();
});

test('new verification codes invalidate earlier session grants until re-verified', function () {
    [$record, $share] = glSetup();
    $owner = User::query()->whereKey($record->created_by)->firstOrFail();
    $proposal = glPauseProposal($owner, $record);

    $code = glRequestCode($share);
    app(VerifyShareVerification::class)->handle($share, ShareVerificationData::fromInput(['code' => $code]));

    // Issuing a fresh code bumps the generation: the old grant is stale.
    glRequestCode($share);
    expect(fn () => app(RespondToShareProposal::class)->handle($share->fresh(), $proposal, ShareProposalResponseData::fromInput(['name' => 'GlGuest']), 'accept'))
        ->toThrow(ValidationException::class);

    $secondCode = glRequestCode($share);
    app(VerifyShareVerification::class)->handle($share->fresh(), ShareVerificationData::fromInput(['code' => $secondCode]));
    app(RespondToShareProposal::class)->handle($share->fresh(), $proposal, ShareProposalResponseData::fromInput(['name' => 'GlGuest']), 'accept');
    expect($proposal->fresh()->status)->toBe(ProposalStatus::Accepted);
});

test('session verification grants expire instead of living forever', function () {
    [$record, $share] = glSetup();
    $owner = User::query()->whereKey($record->created_by)->firstOrFail();
    $proposal = glPauseProposal($owner, $record);

    $code = glRequestCode($share);
    app(VerifyShareVerification::class)->handle($share, ShareVerificationData::fromInput(['code' => $code]));

    $this->travelTo(Carbon::now()->addHours(25));
    expect(fn () => app(RespondToShareProposal::class)->handle($share->fresh(), $proposal, ShareProposalResponseData::fromInput(['name' => 'GlGuest']), 'accept'))
        ->toThrow(ValidationException::class)
        ->and($proposal->fresh()->status)->toBe(ProposalStatus::Sent);
});

test('verification attempts stay exhausted across resends until the window resets', function () {
    [, $share] = glSetup();

    glRequestCode($share);
    for ($attempt = 0; $attempt < 5; $attempt++) {
        expect(fn () => app(VerifyShareVerification::class)->handle($share, ShareVerificationData::fromInput(['code' => '000000'])))
            ->toThrow(ValidationException::class);
    }
    expect($share->fresh()->verification_attempts)->toBe(5);

    // A resend inside the same window does not buy back attempts.
    expect(fn () => app(RequestShareVerification::class)->handle($share->fresh()))
        ->toThrow(ValidationException::class);

    $this->travel(61)->minutes();
    $code = glRequestCode($share->fresh());
    app(VerifyShareVerification::class)->handle($share->fresh(), ShareVerificationData::fromInput(['code' => $code]));
    expect($share->fresh()->verification_level->value)->toBe('verified');
});

test('linking never grants profile membership or record access', function () {
    [$record, $share, $guest] = glSetup();
    app(LinkShareAccount::class)->handle($guest, $share, LinkShareAccountData::fromInput(['consent' => '1']));

    $this->actingAs($guest)->get(route('promises.show', [$record->profile, $record]))->assertNotFound();
    expect($record->profile->members()->where('user_id', $guest->getKey())->exists())->toBeFalse();
});

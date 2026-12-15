<?php

use App\Features\PromiseTracker\Actions\Continuity\NominateTrustedContact;
use App\Features\PromiseTracker\Actions\Continuity\RequestLegacyAccess;
use App\Features\PromiseTracker\Actions\Continuity\ResendTrustedContactVerification;
use App\Features\PromiseTracker\Actions\Continuity\RevokeLegacyAccessRequest;
use App\Features\PromiseTracker\Actions\Continuity\VerifyLegacyAccessRequest;
use App\Features\PromiseTracker\Actions\Continuity\VerifyTrustedContact;
use App\Features\PromiseTracker\Actions\Data\LegacyAccessRequestData;
use App\Features\PromiseTracker\Actions\Data\NominateTrustedContactData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Domain\Enums\TrustedContactStatus;
use App\Features\PromiseTracker\Models\TrustedContact;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Notifications\ContinuityVerificationCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

pest()->use(RefreshDatabase::class);

function resendOtpCode(): string
{
    $found = null;
    $walk = static function (mixed $value) use (&$walk, &$found): void {
        if ($value instanceof ContinuityVerificationCode) {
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
    if (! is_string($found)) {
        throw new RuntimeException('No continuity verification code was sent.');
    }

    return $found;
}

function nominatedContact(User $owner): TrustedContact
{
    $profile = $owner->financialProfiles()->firstOrFail();

    return app(NominateTrustedContact::class)->handle($owner, $profile, NominateTrustedContactData::fromInput([
        'name' => 'Resend Sister',
        'email' => 'resend-sister@example.test',
    ]));
}

test('exhausted trusted contact attempts survive resends until the window expires, then legitimately recover', function () {
    Notification::fake();
    $this->travelTo(Carbon::parse('2026-03-01 08:00:00'));
    $owner = User::factory()->create();
    $contact = nominatedContact($owner);

    for ($attempt = 0; $attempt < VerifyTrustedContact::MAX_ATTEMPTS; $attempt++) {
        expect(fn () => app(VerifyTrustedContact::class)->handle($contact, ShareVerificationData::fromInput(['code' => '000000'])))
            ->toThrow(ValidationException::class);
    }
    expect($contact->fresh()->verification_attempts)->toBe(VerifyTrustedContact::MAX_ATTEMPTS);

    // Resend inside the window cannot reset the attempt budget.
    $this->travel(2)->minutes();
    expect(fn () => app(ResendTrustedContactVerification::class)->handle($owner, $contact))
        ->toThrow(ValidationException::class);

    // After the window expires a resend legitimately restores access.
    $this->travel(61)->minutes();
    app(ResendTrustedContactVerification::class)->handle($owner, $contact);
    expect($contact->fresh()->verification_attempts)->toBe(0);

    $verified = app(VerifyTrustedContact::class)->handle($contact, ShareVerificationData::fromInput(['code' => resendOtpCode()]));
    expect($verified->status)->toBe(TrustedContactStatus::Verified);
});

test('trusted contact resends enforce cooldown and a durable issuance cap', function () {
    Notification::fake();
    $this->travelTo(Carbon::parse('2026-03-01 08:00:00'));
    $owner = User::factory()->create();
    $contact = nominatedContact($owner);
    $resend = fn (): TrustedContact => app(ResendTrustedContactVerification::class)->handle($owner, $contact);

    expect(fn () => $resend())->toThrow(ValidationException::class);

    $this->travel(61)->seconds();
    $resend();
    $this->travel(61)->seconds();
    $resend();
    expect($contact->fresh()->verification_resends)->toBe(3);

    $this->travel(61)->seconds();
    expect(fn () => $resend())->toThrow(ValidationException::class);
    expect($contact->fresh()->verification_resends)->toBe(3);
});

test('legacy access attempts carry across closed requests within the window', function () {
    Notification::fake();
    $this->travelTo(Carbon::parse('2026-03-01 08:00:00'));
    $owner = User::factory()->create();
    $profile = $owner->financialProfiles()->firstOrFail();
    $contact = app(NominateTrustedContact::class)->handle($owner, $profile, NominateTrustedContactData::fromInput([
        'name' => 'Legacy Sister',
        'email' => 'legacy-sister@example.test',
    ]));
    app(VerifyTrustedContact::class)->handle($contact, ShareVerificationData::fromInput(['code' => resendOtpCode()]));
    $contact = $contact->fresh();

    $first = app(RequestLegacyAccess::class)->handle($contact, LegacyAccessRequestData::fromInput([
        'reason' => 'Owner incapacitated',
        'proofReference' => 'Notary reference carry-1',
    ]));
    for ($attempt = 0; $attempt < VerifyLegacyAccessRequest::MAX_ATTEMPTS; $attempt++) {
        expect(fn () => app(VerifyLegacyAccessRequest::class)->handle($first, ShareVerificationData::fromInput(['code' => '000000'])))
            ->toThrow(ValidationException::class);
    }

    app(RevokeLegacyAccessRequest::class)->handle($owner, $first);

    $this->travel(2)->minutes();
    expect(fn () => app(RequestLegacyAccess::class)->handle($contact, LegacyAccessRequestData::fromInput([
        'reason' => 'Owner still incapacitated',
        'proofReference' => 'Notary reference carry-2',
    ])))->toThrow(ValidationException::class);

    $this->travel(61)->minutes();
    $second = app(RequestLegacyAccess::class)->handle($contact, LegacyAccessRequestData::fromInput([
        'reason' => 'Owner still incapacitated',
        'proofReference' => 'Notary reference carry-2',
    ]));
    expect($second->verification_attempts)->toBe(0);

    app(VerifyLegacyAccessRequest::class)->handle($second, ShareVerificationData::fromInput(['code' => resendOtpCode()]));
    expect($second->fresh()->verification_attempts)->toBe(0);
});

<?php

use App\Features\PromiseTracker\Actions\Profiles\UpdateUserProfile;
use App\Features\PromiseTracker\Actions\Data\UpdateUserLocaleData;
use App\Features\PromiseTracker\Actions\Profiles\UpdateUserLocale;
use App\Features\PromiseTracker\Domain\Enums\NotificationType;
use App\Features\PromiseTracker\Actions\Profiles\SetNotificationPreference;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Profile settings')] class extends Component {
    public string $name = '';
    public string $email = '';
    public string $locale = 'en';
    public bool $reminderNotificationsEnabled = true;
    public bool $shareAcknowledgedNotificationsEnabled = true;
    public bool $shareDisputedNotificationsEnabled = true;
    public bool $proposalNotificationsEnabled = true;
    public bool $sharePaymentReportedNotificationsEnabled = true;
    public string $quietHoursStart = '';
    public string $quietHoursEnd = '';
    public string $trustedName = '';
    public string $trustedEmail = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
        $this->locale = Auth::user()->locale;
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $preferences = app(SetNotificationPreference::class);
        $this->reminderNotificationsEnabled = $preferences->isEnabled($user, NotificationType::ReminderDue);
        $this->shareAcknowledgedNotificationsEnabled = $preferences->isEnabled($user, NotificationType::ShareAcknowledged);
        $this->shareDisputedNotificationsEnabled = $preferences->isEnabled($user, NotificationType::ShareDisputed);
        $this->proposalNotificationsEnabled = $preferences->isEnabled($user, NotificationType::ProposalSent);
        $this->sharePaymentReportedNotificationsEnabled = $preferences->isEnabled($user, NotificationType::SharePaymentReported);
        $quietHours = $preferences->quietHours($user);
        $this->quietHoursStart = $quietHours['start'] ?? '';
        $this->quietHoursEnd = $quietHours['end'] ?? '';
    }

    #[Computed]
    public function ownedProfiles(): array
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return [];
        }

        return $user->financialProfiles()
            ->where('owner_user_id', $user->getKey())
            ->orderBy('created_at')
            ->get()
            ->map(fn ($profile): array => [
                'id' => (string) $profile->getKey(),
                'name' => $profile->name,
            ])->all();
    }

    #[Computed]
    public function trustedContacts(): array
    {
        $profile = $this->legacyProfile();

        return $profile === null ? [] : \App\Features\PromiseTracker\Models\TrustedContact::query()
            ->where('financial_profile_id', $profile->getKey())
            ->latest('created_at')
            ->get()
            ->map(fn ($contact): array => [
                'id' => (string) $contact->getKey(),
                'name' => $contact->name,
                'email' => $contact->email,
                'status' => $contact->status->value,
                'review_due_at' => $contact->review_due_at?->format('d M Y'),
                'can_request_url' => $contact->reviewIsCurrent() ? route('legacy.request.form', ['contact' => $contact->getKey()]) : null,
            ])->all();
    }

    #[Computed]
    public function legacyRequests(): array
    {
        $profile = $this->legacyProfile();

        return $profile === null ? [] : \App\Features\PromiseTracker\Models\LegacyAccessRequest::query()
            ->where('financial_profile_id', $profile->getKey())
            ->with('trustedContact')
            ->latest('created_at')
            ->get()
            ->map(fn ($request): array => [
                'id' => (string) $request->getKey(),
                'contact_name' => $request->trustedContact->name,
                'status' => $request->effectiveStatus()->value,
                'proof_reference' => $request->proof_reference,
                'created_at' => $request->created_at->format('d M Y'),
            ])->all();
    }

    private function legacyProfile(): ?\App\Features\PromiseTracker\Models\FinancialProfile
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return null;
        }
        $owned = $user->financialProfiles()->where('owner_user_id', $user->getKey())->first();
        if ($owned !== null) {
            return $owned;
        }

        return $user->financialProfiles()
            ->whereHas('members', fn ($query): mixed => $query->where('user_id', $user->getKey())->where('role', \App\Features\PromiseTracker\Domain\Enums\MemberRole::Editor->value)->whereNotNull('accepted_at')->whereNull('revoked_at'))
            ->first();
    }

    public function nominateTrustedContact(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $profile = $this->legacyProfile();
        abort_unless($profile !== null, 404);
        app(\App\Features\PromiseTracker\Actions\Continuity\NominateTrustedContact::class)->handle(
            $user,
            $profile,
            \App\Features\PromiseTracker\Actions\Data\NominateTrustedContactData::fromInput([
                'name' => $this->trustedName,
                'email' => $this->trustedEmail,
            ]),
        );
        $this->reset(['trustedName', 'trustedEmail']);
        unset($this->trustedContacts);
    }

    public function revokeTrustedContact(string $contactId): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $contact = \App\Features\PromiseTracker\Models\TrustedContact::query()->whereKey($contactId)->firstOrFail();
        app(\App\Features\PromiseTracker\Actions\Continuity\RevokeTrustedContact::class)->handle($user, $contact);
        unset($this->trustedContacts);
    }

    public function resendTrustedContact(string $contactId): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $contact = \App\Features\PromiseTracker\Models\TrustedContact::query()->whereKey($contactId)->firstOrFail();
        app(\App\Features\PromiseTracker\Actions\Continuity\ResendTrustedContactVerification::class)->handle($user, $contact);
        unset($this->trustedContacts);
    }

    public function reviewTrustedContact(string $contactId): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $contact = \App\Features\PromiseTracker\Models\TrustedContact::query()->whereKey($contactId)->firstOrFail();
        app(\App\Features\PromiseTracker\Actions\Continuity\ReviewTrustedContact::class)->handle($user, $contact);
        unset($this->trustedContacts);
    }

    public function approveLegacyRequest(string $requestId): void
    {
        $this->reviewLegacyRequest($requestId, 'approve');
    }

    public function denyLegacyRequest(string $requestId): void
    {
        $this->reviewLegacyRequest($requestId, 'deny');
    }

    public function revokeLegacyRequest(string $requestId): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $request = \App\Features\PromiseTracker\Models\LegacyAccessRequest::query()->whereKey($requestId)->firstOrFail();
        app(\App\Features\PromiseTracker\Actions\Continuity\RevokeLegacyAccessRequest::class)->handle($user, $request);
        unset($this->legacyRequests);
    }

    private function reviewLegacyRequest(string $requestId, string $decision): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $request = \App\Features\PromiseTracker\Models\LegacyAccessRequest::query()->whereKey($requestId)->firstOrFail();
        app(\App\Features\PromiseTracker\Actions\Continuity\ReviewLegacyAccessRequest::class)->handle($user, $request, $decision);
        unset($this->legacyRequests);
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(UpdateUserProfile $updateUserProfile): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        $updated = $updateUserProfile->handle($user, ['name' => $this->name, 'email' => $this->email]);
        $this->name = $updated->name;
        $this->email = $updated->email;

        Flux::toast(variant: 'success', text: __('Profile updated.'));
    }

    public function updateLocale(UpdateUserLocale $updateUserLocale): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $user = $updateUserLocale->handle($user, UpdateUserLocaleData::fromInput(['locale' => $this->locale]));
        $this->locale = $user->locale;

        Flux::toast(variant: 'success', text: __('app.language_saved'));
    }

    public function updatedReminderNotificationsEnabled(bool $enabled): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        app(SetNotificationPreference::class)->handle($user, NotificationType::ReminderDue, $enabled);

        Flux::toast(variant: 'success', text: $enabled ? __('app.notification_preference_enabled') : __('app.notification_preference_disabled'));
    }

    public function updatedShareAcknowledgedNotificationsEnabled(bool $enabled): void
    {
        $this->updateNotificationPreference(NotificationType::ShareAcknowledged, $enabled);
    }

    public function updatedShareDisputedNotificationsEnabled(bool $enabled): void
    {
        $this->updateNotificationPreference(NotificationType::ShareDisputed, $enabled);
    }

    public function updatedProposalNotificationsEnabled(bool $enabled): void
    {
        foreach ([NotificationType::ProposalSent, NotificationType::ProposalAccepted, NotificationType::ProposalDeclined, NotificationType::ProposalCountered, NotificationType::ProposalExpired] as $type) {
            $this->updateNotificationPreference($type, $enabled, false);
        }
        Flux::toast(variant: 'success', text: $enabled ? __('app.notification_preference_enabled') : __('app.notification_preference_disabled'));
    }

    public function updatedSharePaymentReportedNotificationsEnabled(bool $enabled): void
    {
        $this->updateNotificationPreference(NotificationType::SharePaymentReported, $enabled);
    }

    public function saveQuietHours(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $start = $this->quietHoursStart !== '' ? $this->quietHoursStart : null;
        $end = $this->quietHoursEnd !== '' ? $this->quietHoursEnd : null;
        app(SetNotificationPreference::class)->setQuietHours($user, $start, $end);

        Flux::toast(variant: 'success', text: __('app.quiet_hours_saved'));
    }

    private function updateNotificationPreference(NotificationType $type, bool $enabled, bool $toast = true): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        app(SetNotificationPreference::class)->handle($user, $type, $enabled);

        if ($toast) {
            Flux::toast(variant: 'success', text: $enabled ? __('app.notification_preference_enabled') : __('app.notification_preference_disabled'));
        }
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('home', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail && ! Auth::user()->hasVerifiedEmail();
    }

    #[Computed]
    public function showDeleteUser(): bool
    {
        return ! Auth::user() instanceof MustVerifyEmail
            || (Auth::user() instanceof MustVerifyEmail && Auth::user()->hasVerifiedEmail());
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading class="sr-only">{{ __('Profile settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Profile')" :subheading="__('Update your name and email address')">
        <form wire:submit="updateProfileInformation" class="my-6 w-full space-y-6">
            <flux:input wire:model="name" :label="__('Name')" type="text" required autofocus autocomplete="name" />

            <div>
                <flux:input wire:model="email" :label="__('Email')" type="email" required autocomplete="email" />

                @if ($this->hasUnverifiedEmail)
                    <div>
                        <flux:text class="mt-4">
                            {{ __('Your email address is unverified.') }}

                            <flux:link class="text-sm cursor-pointer" wire:click.prevent="resendVerificationNotification" wire:loading.attr="disabled">
                                {{ __('Click here to re-send the verification email.') }}
                            </flux:link>
                        </flux:text>

                        @if (session('status') === 'verification-link-sent')
                            <flux:text class="mt-2 font-medium !dark:text-green-400 !text-green-600">
                                {{ __('A new verification link has been sent to your email address.') }}
                            </flux:text>
                        @endif
                    </div>
                @endif
            </div>

            <div class="flex items-center gap-4">
                <div class="flex items-center justify-end">
                    <flux:button variant="primary" type="submit" wire:loading.attr="disabled" class="w-full" data-test="update-profile-button">
                        {{ __('Save') }}
                    </flux:button>
                </div>

            </div>
        </form>

        <form wire:submit="updateLocale" class="my-6 w-full space-y-4 border-t border-zinc-200/80 pt-6 dark:border-zinc-700/80">
            <flux:heading size="sm">{{ __('app.language') }}</flux:heading>
            <flux:select wire:model="locale" :label="__('app.language')" required>
                <flux:select.option value="en">English</flux:select.option>
                <flux:select.option value="ms">Bahasa Melayu</flux:select.option>
            </flux:select>
            <flux:button variant="primary" type="submit" wire:loading.attr="disabled">{{ __('app.save_language') }}</flux:button>
        </form>

        <div class="border-t border-zinc-200/80 pt-6 dark:border-zinc-700/80">
            <flux:heading size="sm">{{ __('app.notifications_title') }}</flux:heading>
            <flux:text class="mt-1 text-sm">{{ __('app.notification_settings_intro') }}</flux:text>
            <label class="mt-4 flex items-start gap-3 text-sm">
                <input wire:model.live="reminderNotificationsEnabled" type="checkbox" class="mt-1 rounded border-zinc-300 text-emerald-600" />
                <span><span class="font-medium">{{ __('app.reminder_notifications_label') }}</span><span class="block text-zinc-500">{{ __('app.reminder_notifications_help') }}</span></span>
            </label>
            <label class="mt-4 flex items-start gap-3 text-sm">
                <input wire:model.live="shareAcknowledgedNotificationsEnabled" type="checkbox" class="mt-1 rounded border-zinc-300 text-emerald-600" />
                <span><span class="font-medium">{{ __('app.share_acknowledged_label') }}</span><span class="block text-zinc-500">{{ __('app.share_acknowledged_help') }}</span></span>
            </label>
            <label class="mt-4 flex items-start gap-3 text-sm">
                <input wire:model.live="shareDisputedNotificationsEnabled" type="checkbox" class="mt-1 rounded border-zinc-300 text-emerald-600" />
                <span><span class="font-medium">{{ __('app.share_disputed_label') }}</span><span class="block text-zinc-500">{{ __('app.share_disputed_help') }}</span></span>
            </label>
            <label class="mt-4 flex items-start gap-3 text-sm">
                <input wire:model.live="proposalNotificationsEnabled" type="checkbox" class="mt-1 rounded border-zinc-300 text-emerald-600" />
                <span><span class="font-medium">{{ __('app.proposal_notifications_label') }}</span><span class="block text-zinc-500">{{ __('app.proposal_notifications_help') }}</span></span>
            </label>
            <label class="mt-4 flex items-start gap-3 text-sm">
                <input wire:model.live="sharePaymentReportedNotificationsEnabled" type="checkbox" class="mt-1 rounded border-zinc-300 text-emerald-600" />
                <span><span class="font-medium">{{ __('app.share_payment_reported_label') }}</span><span class="block text-zinc-500">{{ __('app.share_payment_reported_help') }}</span></span>
            </label>
            <form wire:submit="saveQuietHours" class="mt-5 grid gap-3 sm:grid-cols-[1fr_1fr_auto]">
                <flux:input wire:model="quietHoursStart" type="time" :label="__('app.quiet_hours_start')" :description="__('app.quiet_hours_help')" />
                <flux:input wire:model="quietHoursEnd" type="time" :label="__('app.quiet_hours_end')" />
                <div class="flex items-end"><flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('app.quiet_hours_save') }}</flux:button></div>
            </form>
            @error('quietHoursStart')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
            @error('quietHoursEnd')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        </div>

        <div class="border-t border-zinc-200/80 pt-6 dark:border-zinc-700/80">
            <flux:heading size="sm">{{ __('legacy.nominate_title') }}</flux:heading>
            <flux:text class="mt-1 text-sm">{{ __('legacy.nominate_intro') }} {{ __('legacy.legal_note') }}</flux:text>
            @if ($this->legacyProfile()?->owner_user_id === auth()->id())
            <form wire:submit="nominateTrustedContact" class="mt-4 grid gap-3 sm:grid-cols-3">
                <flux:input wire:model="trustedName" :label="__('legacy.nominate_name')" required />
                <flux:input wire:model="trustedEmail" :label="__('legacy.nominate_email')" type="email" required />
                <div class="flex items-end"><flux:button type="submit" variant="primary">{{ __('legacy.nominate') }}</flux:button></div>
            </form>
            @endif
            @error('email')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
            @error('name')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror

            <div class="mt-4 space-y-2">
                @foreach ($this->trustedContacts as $contact)
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-zinc-50 px-4 py-3 text-sm dark:bg-zinc-900" wire:key="trusted-{{ $contact['id'] }}">
                        <span>{{ $contact['name'] }} · {{ $contact['email'] }} · {{ $contact['status'] }}@if ($contact['review_due_at']) · {{ __('legacy.review_due', ['date' => $contact['review_due_at']]) }} @endif</span>
                        <span class="flex gap-2">
                            @if ($contact['can_request_url'])
                                <a class="underline" href="{{ $contact['can_request_url'] }}">{{ __('legacy.request_title') }}</a>
                            @endif
                            @if ($contact['status'] === 'nominated')
                                <button type="button" wire:click="resendTrustedContact('{{ $contact['id'] }}')" class="underline">{{ __('legacy.resend_code') }}</button>
                            @endif
                            @if ($contact['status'] === 'verified')
                                <button type="button" wire:click="reviewTrustedContact('{{ $contact['id'] }}')" class="underline">{{ __('legacy.review') }}</button>
                            @endif
                            @if ($contact['status'] !== 'revoked')
                                <button type="button" wire:click="revokeTrustedContact('{{ $contact['id'] }}')" wire:confirm="{{ __('legacy.revoke') }}?" class="underline">{{ __('legacy.revoke') }}</button>
                            @endif
                        </span>
                    </div>
                @endforeach
            </div>

            <flux:heading size="sm" class="mt-6">{{ __('legacy.access_requests') }}</flux:heading>
            <div class="mt-3 space-y-2">
                @foreach ($this->legacyRequests as $legacyRequest)
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-zinc-50 px-4 py-3 text-sm dark:bg-zinc-900" wire:key="legacy-request-{{ $legacyRequest['id'] }}">
                        <span>{{ $legacyRequest['contact_name'] }} · {{ __('legacy.statuses.'.$legacyRequest['status']) }} · {{ $legacyRequest['created_at'] }} · {{ $legacyRequest['proof_reference'] }}</span>
                        <span class="flex gap-2">
                            @if ($legacyRequest['status'] === 'under_review')
                                <button type="button" wire:click="approveLegacyRequest('{{ $legacyRequest['id'] }}')" class="underline">{{ __('legacy.approve') }}</button>
                                <button type="button" wire:click="denyLegacyRequest('{{ $legacyRequest['id'] }}')" class="underline">{{ __('legacy.deny') }}</button>
                            @endif
                            @if (in_array($legacyRequest['status'], ['requested', 'under_review', 'approved']))
                                <button type="button" wire:click="revokeLegacyRequest('{{ $legacyRequest['id'] }}')" wire:confirm="{{ __('legacy.revoke') }}?" class="underline">{{ __('legacy.revoke') }}</button>
                            @endif
                        </span>
                    </div>
                @endforeach
            </div>
            @error('decision')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror

            <form method="POST" action="{{ route('legacy.package.download') }}" class="mt-6 grid gap-3 border-t border-zinc-200/80 pt-4 sm:grid-cols-3 dark:border-zinc-700">
                @csrf
                <flux:heading size="sm" class="sm:col-span-3">{{ __('legacy.package_title') }}</flux:heading>
                <flux:text class="sm:col-span-3">{{ __('legacy.package_help') }}</flux:text>
                <flux:select name="profile_id" :label="__('legacy.package_profile')" required>
                    @foreach ($this->ownedProfiles as $ownedProfile)
                        <flux:select.option value="{{ $ownedProfile['id'] }}">{{ $ownedProfile['name'] }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input type="password" name="passphrase" :label="__('legacy.package_passphrase')" required autocomplete="new-password" />
                <flux:input type="password" name="passphrase_confirmation" :label="__('legacy.package_passphrase_confirmation')" required autocomplete="new-password" />
                <div class="flex items-end"><flux:button type="submit" variant="primary">{{ __('legacy.package_download') }}</flux:button></div>
                @error('passphrase')<p class="text-sm text-red-700 sm:col-span-3" role="alert">{{ $message }}</p>@enderror
            </form>
        </div>

        @if ($this->showDeleteUser)
            <div class="my-6 space-y-2 border-t border-zinc-200/80 pt-6 dark:border-zinc-700/80">
                <flux:heading size="sm">{{ __('app.private_recovery_title') }}</flux:heading>
                <flux:button :href="route('workspaces.index')">{{ __('app.workspace_memberships') }}</flux:button>
                <flux:text>{{ __('app.private_recovery_intro') }}</flux:text>
                <flux:button :href="route('private-recovery.index')">{{ __('app.private_recovery_title') }}</flux:button>
                <flux:button :href="route('private-notes.index')">{{ __('app.manage_private_notes') }}</flux:button>
                <flux:button :href="route('private-notes.export')">{{ __('app.export_private_notes') }}</flux:button>
                <flux:text>{{ __('app.export_private_notes_intro') }}</flux:text>
                <flux:button :href="route('private-statements.export')">{{ __('app.export_private_statements') }}</flux:button>
                <flux:text>{{ __('app.export_private_statements_intro') }}</flux:text>
            </div>
        @endif

        @if ($this->showDeleteUser)
            <livewire:pages::settings.delete-user-form />
        @endif
    </x-pages::settings.layout>
</section>

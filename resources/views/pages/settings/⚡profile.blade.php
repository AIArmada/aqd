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

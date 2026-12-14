<?php

use App\Features\PromiseTracker\Concerns\PasswordValidationRules;
use App\Features\PromiseTracker\Actions\Auth\CancelAccountDeletionReview;
use App\Features\PromiseTracker\Actions\Auth\DeleteUserAccount;
use App\Features\PromiseTracker\Actions\Auth\Logout;
use App\Features\PromiseTracker\Actions\Auth\RequestAccountDeletionReview;
use App\Features\PromiseTracker\Domain\Queries\AccountDeletionReadiness;
use App\Features\PromiseTracker\Models\AccountDeletionReview;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    use PasswordValidationRules;

    public string $password = '';

    public bool $disposeOwnedEvidence = false;

    public bool $retainHistoricalAttribution = false;

    #[Locked]
    public bool $canRetainHistoricalAttribution = false;

    #[Locked]
    public bool $reviewed = false;

    /** @var list<string> */
    #[Locked]
    public array $blockers = [];

    public function reviewDeletion(AccountDeletionReadiness $readiness): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        $this->reset('disposeOwnedEvidence', 'retainHistoricalAttribution');
        $this->blockers = $readiness->blockers($user);
        $this->canRetainHistoricalAttribution = array_diff($this->blockers, $readiness->blockers($user, retainHistoricalAttribution: true)) !== [];
        $this->reviewed = true;
    }

    #[Computed]
    public function deletionReview(): ?AccountDeletionReview
    {
        return AccountDeletionReview::query()->where('user_id', Auth::id())->first();
    }

    public function requestReview(RequestAccountDeletionReview $request): void
    {
        try {
            $this->validate(['password' => $this->currentPasswordRules()]);
            $user = Auth::user();
            abort_unless($user instanceof User, 401);
            $request->handle($user);
        } finally {
            $this->reset('password');
        }
        unset($this->deletionReview);
    }

    public function cancelReview(CancelAccountDeletionReview $cancel): void
    {
        try {
            $this->validate(['password' => $this->currentPasswordRules()]);
            $user = Auth::user();
            abort_unless($user instanceof User, 401);
            $cancel->handle($user);
        } finally {
            $this->reset('password');
        }
        unset($this->deletionReview);
    }

    public function deleteUser(Logout $logout, DeleteUserAccount $delete): void
    {
        try {
            $this->validate([
                'password' => $this->currentPasswordRules(),
            ]);

            $user = Auth::user();
            abort_unless($user instanceof User, 401);
            $delete->handle(
                $user,
                disposeOwnedEvidence: $this->reviewed && $this->disposeOwnedEvidence && in_array('app.account_deletion_evidence_review', $this->blockers, true),
                retainHistoricalAttribution: $this->reviewed && $this->canRetainHistoricalAttribution && $this->retainHistoricalAttribution,
            );
        } finally {
            $this->reset('password', 'disposeOwnedEvidence', 'retainHistoricalAttribution');
        }

        $logout();

        $this->redirect('/', navigate: true);
    }
}; ?>

<flux:modal name="confirm-user-deletion" :show="$errors->isNotEmpty() || $reviewed" focusable class="max-w-lg">
    <form method="POST" wire:submit="deleteUser" class="space-y-6">
        <div>
            <flux:heading size="lg">{{ __('Are you sure you want to delete your account?') }}</flux:heading>

            <flux:subheading>
                {{ __('app.account_deletion_confirmation') }}
            </flux:subheading>
        </div>

        <flux:button type="button" wire:click="reviewDeletion" wire:loading.attr="disabled">{{ __('app.account_deletion_review') }}</flux:button>
        @if ($reviewed)
            <div role="status" class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                @if ($blockers === [])
                    <flux:text>{{ __('app.account_deletion_review_clear') }}</flux:text>
                @else
                    <flux:text>{{ __('app.account_deletion_review_blocked') }}</flux:text>
                    <ul class="list-disc space-y-2 ps-5 text-sm">
                        @foreach ($blockers as $blocker)
                            <li>{{ __($blocker) }}</li>
                        @endforeach
                    </ul>
                    @if (in_array('app.account_deletion_evidence_review', $blockers, true))
                        <flux:checkbox wire:model="disposeOwnedEvidence" :label="__('app.account_deletion_evidence_consent')" />
                    @endif
                    @if ($canRetainHistoricalAttribution)
                        <flux:text>{{ __('app.account_deletion_retained_history_intro') }}</flux:text>
                        <flux:checkbox wire:model="retainHistoricalAttribution" :label="__('app.account_deletion_retained_history_consent')" />
                    @endif
                    <div class="flex flex-wrap gap-3">
                        <flux:link :href="route('workspaces.index')">{{ __('app.workspace_memberships') }}</flux:link>
                        <flux:link :href="route('private-recovery.index')">{{ __('app.private_recovery_title') }}</flux:link>
                        <flux:link :href="route('private-statements.export')">{{ __('app.export_private_statements') }}</flux:link>
                    </div>
                @endif
            </div>
        @endif

        @if ($this->deletionReview)
            <div role="status" class="space-y-2 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                @if ($this->deletionReview->reviewed_at)
                    <flux:text>{{ __('app.account_deletion_review_returned') }}</flux:text>
                    @foreach ($this->deletionReview->blockers as $blocker)
                        <flux:text>{{ __($blocker) }}</flux:text>
                    @endforeach
                @else
                    <flux:text>{{ __('app.account_deletion_review_pending') }}</flux:text>
                @endif
                <flux:button type="button" wire:click="cancelReview" wire:loading.attr="disabled">{{ __('app.account_deletion_cancel_review') }}</flux:button>
            </div>
        @endif
        @if ($reviewed && array_diff($blockers, ['app.account_deletion_evidence_review']) !== [] && (! $this->deletionReview || $this->deletionReview->reviewed_at))
            <flux:text>{{ __('app.account_deletion_request_review_intro') }}</flux:text>
            <flux:button type="button" wire:click="requestReview" wire:loading.attr="disabled">{{ __('app.account_deletion_request_review') }}</flux:button>
        @endif

        <flux:input wire:model="password" :label="__('Password')" type="password" viewable />

        <flux:error name="account" />
        @error('account')
            <flux:link :href="route('private-recovery.index')">{{ __('app.private_recovery_title') }}</flux:link>
        @enderror

        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <flux:modal.close>
                <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
            </flux:modal.close>

            <flux:button variant="danger" type="submit" wire:loading.attr="disabled" data-test="confirm-delete-user-button">
                {{ __('Delete account') }}
            </flux:button>
        </div>
    </form>
</flux:modal>

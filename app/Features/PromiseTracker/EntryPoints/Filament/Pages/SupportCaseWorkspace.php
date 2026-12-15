<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Filament\Pages;

use App\Features\PromiseTracker\Actions\Staff\RevokeProfileInvite;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\SupportAccessGrantStatus;
use App\Features\PromiseTracker\Domain\Enums\SupportCaseStatus;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Presenters\PaymentDestinationPresenter;
use App\Features\PromiseTracker\Domain\Queries\AttachmentVisibilityQuery;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\PaymentDestination;
use App\Features\PromiseTracker\Models\ProfileInvite;
use App\Features\PromiseTracker\Models\ProfileMember;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\SupportAccessGrant;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SupportAuditLogger;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

class SupportCaseWorkspace extends Page
{
    #[\Override]
    protected static ?string $slug = 'support-cases/{record}/workspace';

    #[\Override]
    protected static bool $shouldRegisterNavigation = false;

    #[\Override]
    protected string $view = 'filament.pages.support-case-workspace';

    #[Locked]
    public string $caseId;

    public function mount(string $record): void
    {
        $this->caseId = $record;
        $this->supportCase($this->freshActor());
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $actor = $this->freshActor();
        $case = $this->supportCase($actor);
        $supportCase = $case;
        $profile = $case->profile;
        abort_unless($profile instanceof FinancialProfile, 404);
        $grant = $case->activeGrant();
        if ($grant === null) {
            $this->auditWorkspaceViewOnce($case, null, $actor);

            return [
                'supportCase' => $case,
                'profile' => $profile,
                'grant' => null,
                'canViewRecords' => false,
                'canViewMembers' => false,
                'records' => [],
                'attachments' => [],
                'parties' => [],
                'members' => [],
                'invites' => [],
            ];
        }

        $canViewRecords = $actor->can('profileRecord.view');
        $canViewMembers = $actor->can('profileMember.view');
        $records = [];
        $attachments = [];
        $parties = [];
        $members = [];
        $invites = [];
        $recordIds = [];
        $partyIds = [];
        $attachmentIds = [];

        if ($canViewRecords) {
            $sharedRecords = Record::query()->where('records.profile_id', $profile->getKey())->where('visibility', RecordVisibility::Shared->value);
            $visibleRecords = (clone $sharedRecords)->with([
                'obligations.moneyMovements',
                'obligations.quantityReturns',
                'obligations.quantitySubject',
            ])->get();
            $recordIds = $visibleRecords->modelKeys();
            $records = $visibleRecords->map(fn (Record $record) => [
                'title' => $record->title,
                'obligations' => $record->obligations->map(fn (Obligation $obligation) => [
                    'title' => $obligation->title,
                    'status' => $obligation->status->value,
                    'direction' => $obligation->direction->value,
                    'quantity_subject' => $obligation->quantitySubject === null ? null : [
                        'description' => $obligation->quantitySubject->name,
                        'unit' => $obligation->quantitySubject->unit,
                        'total_quantity' => $obligation->quantitySubject->total,
                        'fractionable' => $obligation->quantitySubject->is_fractionable,
                    ],
                    'movements' => $obligation->moneyMovements->map(fn (MoneyMovement $movement) => [
                        'entry' => $movement->entry->value,
                        'amount' => new Money($movement->amount_minor, $movement->currency)->formatWithCode(),
                        'status' => $movement->status->value,
                        'occurred_on' => $movement->occurred_on->toDateString(),
                    ])->all(),
                    'quantity_returns' => $obligation->quantityReturns->map(fn (QuantityReturn $quantityReturn) => [
                        'quantity' => $quantityReturn->quantity,
                        'status' => $quantityReturn->status->value,
                        'occurred_on' => $quantityReturn->occurred_on->toDateString(),
                    ])->all(),
                ])->all(),
            ])->all();

            $visibleParties = $profile->parties()->inNamespace(null)->with(['contacts', 'paymentDestinations'])->get();
            $partyIds = $visibleParties->modelKeys();
            $parties = $visibleParties->map(
                fn (Party $party): array => [
                    'name' => $party->display_name,
                    'contacts' => $party->contacts->map(fn (PartyContact $contact): array => ['label' => $contact->label, 'value' => $contact->value])->all(),
                    'destinations' => $party->paymentDestinations->map(fn (PaymentDestination $destination): string => app(PaymentDestinationPresenter::class)->masked($destination))->all(),
                ],
            )->all();

            $visibleAttachments = app(AttachmentVisibilityQuery::class)->forRecords($profile, (clone $sharedRecords)->select('records.id'), false)->latest('created_at')->get([
                'id',
                'original_name',
                'category',
                'mime',
                'size_bytes',
                'created_at',
            ]);
            $attachmentIds = $visibleAttachments->modelKeys();
            $attachments = $visibleAttachments->map(fn (Attachment $attachment): array => [
                'original_name' => $attachment->original_name,
                'category' => $attachment->category->value,
                'mime' => $attachment->mime,
                'size_bytes' => $attachment->size_bytes,
                'created_at' => $attachment->created_at->toDateTimeString(),
            ])->all();
        }

        if ($canViewMembers) {
            $members = $profile->members()->with('user')->get()->map(fn (ProfileMember $member): array => [
                'name' => $member->user?->name,
                'email' => $member->user?->email,
                'role' => $member->role->value,
                'accepted_at' => $member->accepted_at?->toDateTimeString(),
                'revoked_at' => $member->revoked_at?->toDateTimeString(),
            ])->all();

            $invites = $profile->invites()->latest()->get(['id', 'email', 'role', 'expires_at', 'accepted_at', 'revoked_at'])->map(
                fn (ProfileInvite $invite): array => [
                    'id' => (string) $invite->getKey(),
                    'email' => $invite->email,
                    'role' => $invite->role->value,
                    'expires_at' => $invite->expires_at->toDateTimeString(),
                    'accepted_at' => $invite->accepted_at?->toDateTimeString(),
                    'revoked_at' => $invite->revoked_at?->toDateTimeString(),
                    'usable' => $invite->isUsable(),
                ],
            )->all();
        }

        $grantIsStillActive = $case->grants()
            ->whereKey($grant->getKey())
            ->where('status', SupportAccessGrantStatus::Approved->value)
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', now())
            ->where('expires_at', '>', now())
            ->whereHas('supportCase', fn (Builder $query): Builder => $query->where('status', SupportCaseStatus::Open->value))
            ->exists();

        abort_unless($grantIsStillActive, 403);

        $actor = $this->freshActor();
        Gate::forUser($actor)->authorize('view', $case);
        abort_if($canViewRecords && ! $actor->can('profileRecord.view'), 403);
        abort_if($canViewMembers && ! $actor->can('profileMember.view'), 403);

        if ($canViewRecords) {
            $currentRecords = Record::query()->where('records.profile_id', $profile->getKey())->where('visibility', RecordVisibility::Shared->value);
            abort_if(array_diff($recordIds, (clone $currentRecords)->pluck('id')->all()) !== [], 403);
            abort_if(array_diff($partyIds, $profile->parties()->inNamespace(null)->pluck('id')->all()) !== [], 403);
            abort_if(array_diff($attachmentIds, app(AttachmentVisibilityQuery::class)->forRecords($profile, $currentRecords->select('records.id'), false)->pluck('attachments.id')->all()) !== [], 403);
        }

        $this->auditWorkspaceViewOnce($case, $grant, $actor, $canViewRecords || $canViewMembers);

        return compact('supportCase', 'profile', 'grant', 'canViewRecords', 'canViewMembers', 'records', 'attachments', 'parties', 'members', 'invites');
    }

    public function revokeInvite(string $inviteId): void
    {
        $actor = $this->freshActor();
        $case = $this->supportCase($actor);
        $profile = $case->profile;
        abort_unless($profile instanceof FinancialProfile, 404);
        $invite = $profile->invites()->whereKey($inviteId)->firstOrFail();

        app(RevokeProfileInvite::class)->handle($actor, $invite, $case);
    }

    private function freshActor(): User
    {
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof User, 403);

        $fresh = User::query()->find($actor->getKey());
        abort_unless($fresh instanceof User, 403);

        return $fresh;
    }

    private function supportCase(User $actor): SupportCase
    {
        $case = SupportCase::query()->with('profile')->findOrFail($this->caseId);
        Gate::forUser($actor)->authorize('view', $case);

        return $case;
    }

    private function auditWorkspaceViewOnce(SupportCase $case, ?SupportAccessGrant $grant, User $actor, bool $viewedProfileData = false): void
    {
        $action = $viewedProfileData ? 'profile_data.viewed' : 'support_case.viewed';
        $key = implode(':', [
            'support-case-workspace-viewed',
            (string) $actor->getAuthIdentifier(),
            (string) $case->getKey(),
            (string) ($grant?->getKey() ?? 'none'),
            $action,
        ]);

        if (session()->has($key)) {
            return;
        }

        if ($grant !== null && $viewedProfileData) {
            app(SupportAuditLogger::class)->record($actor, $action, $case, $case->profile, metadata: ['resource' => 'workspace', 'grant_id' => (string) $grant->getKey()]);
        } else {
            app(SupportAuditLogger::class)->record($actor, 'support_case.viewed', $case, subject: $case);
        }

        session()->put($key, true);
    }
}

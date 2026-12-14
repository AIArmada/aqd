<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Auth;

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\DeleteNotificationPreference;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\NotificationPreference;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\ObligationChargeTerm;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyContact;
use App\Features\PromiseTracker\Models\PartyRelationship;
use App\Features\PromiseTracker\Models\PaymentDestination;
use App\Features\PromiseTracker\Models\ProfileInvite;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\Reminder;
use App\Features\PromiseTracker\Models\SupportAccessGrant;
use App\Features\PromiseTracker\Models\SupportAuditEntry;
use App\Features\PromiseTracker\Models\SupportCase;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class DeleteUserAccount
{
    public function __construct(private DeleteNotificationPreference $deletePreference) {}

    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            $this->ensureWorkspaceDataIsSafeToDelete($locked);

            foreach (NotificationPreference::query()->whereMorphedTo('user', $locked)->get() as $preference) {
                if (! $this->deletePreference->execute($locked, $preference->id)) {
                    throw new RuntimeException('Unable to delete notification preference.');
                }
            }

            if (! $locked->delete()) {
                throw new RuntimeException('Unable to delete account.');
            }
        });
    }

    private function ensureWorkspaceDataIsSafeToDelete(User $user): void
    {
        $userId = $user->getKey();
        $ownedProfiles = FinancialProfile::query()
            ->where('owner_user_id', $userId)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        $ownedWorkspaceRecords = Record::query()->whereIn('profile_id', $ownedProfiles)
            ->where(fn (Builder $records): Builder => $records
                ->where('visibility', RecordVisibility::Shared->value)
                ->orWhereNull('created_by')
                ->orWhere('created_by', '!=', $userId))
            ->exists();
        $otherRecords = Record::query()->where('created_by', $userId)
            ->whereNotIn('profile_id', $ownedProfiles)
            ->exists();
        $otherPrivatePeople = Party::query()->where('private_owner_id', $userId)
            ->whereNotIn('profile_id', $ownedProfiles)
            ->exists();
        $ownedOtherPrivatePeople = Party::query()->whereIn('profile_id', $ownedProfiles)
            ->whereNotNull('private_owner_id')
            ->where('private_owner_id', '!=', $userId)
            ->exists();
        $otherMembers = FinancialProfile::query()->whereIn('id', $ownedProfiles)
            ->whereHas('members', fn (Builder $members): Builder => $members
                ->where('user_id', '!=', $userId)
                ->whereNotNull('accepted_at')
                ->whereNull('revoked_at'))
            ->exists();
        $issuedShares = RecordShare::query()->where('created_by', $userId)->exists();

        $externalMovements = MoneyMovement::query()->where('recorded_by', $userId)
            ->whereHas('obligation.record', fn (Builder $records): Builder => $records->whereNotIn('profile_id', $ownedProfiles))->exists();
        $externalReturns = QuantityReturn::query()->where('recorded_by', $userId)
            ->whereHas('obligation.record', fn (Builder $records): Builder => $records->whereNotIn('profile_id', $ownedProfiles))->exists();
        $externalChargeAttestations = ObligationChargeTerm::query()->where('fixed_total_agreed_upfront_by', $userId)
            ->whereHas('obligation.record', fn (Builder $records): Builder => $records->whereNotIn('profile_id', $ownedProfiles))->exists();
        $externalReminders = Reminder::query()->where('created_by', $userId)
            ->whereHas('obligation.record', fn (Builder $records): Builder => $records->whereNotIn('profile_id', $ownedProfiles))->exists();
        $externalEvidence = Attachment::withTrashed()->where('recorded_by', $userId)->whereNotIn('profile_id', $ownedProfiles)->exists();
        $externalInvites = ProfileInvite::query()->where('invited_by', $userId)->whereNotIn('profile_id', $ownedProfiles)->exists();
        $externalContacts = PartyContact::query()->where('created_by', $userId)
            ->whereHas('party', fn (Builder $parties): Builder => $parties->whereNotIn('profile_id', $ownedProfiles))->exists();
        $externalDestinations = PaymentDestination::query()->where(fn (Builder $destinations): Builder => $destinations->where('created_by', $userId)->orWhere('verified_by', $userId))
            ->whereHas('party', fn (Builder $parties): Builder => $parties->whereNotIn('profile_id', $ownedProfiles))->exists();
        $externalRelationships = PartyRelationship::query()->where('created_by', $userId)->whereNotIn('profile_id', $ownedProfiles)->exists();
        $retainedSupportHistory = SupportCase::query()->where('opened_by', $userId)->orWhere('closed_by', $userId)->orWhereIn('profile_id', $ownedProfiles)->exists()
            || SupportAccessGrant::query()->where('requested_by', $userId)->orWhere('approved_by', $userId)->orWhere('revoked_by', $userId)->exists()
            || SupportAuditEntry::query()->where('actor_id', $userId)->orWhereIn('profile_id', $ownedProfiles)->exists();
        $ownedStoredFiles = Attachment::query()->whereIn('profile_id', $ownedProfiles)->whereNotNull('disk_path')->exists();

        if ($retainedSupportHistory) {
            throw ValidationException::withMessages(['account' => __('app.account_deletion_support_review')]);
        }

        if ($ownedStoredFiles) {
            throw ValidationException::withMessages(['account' => __('app.account_deletion_evidence_review')]);
        }

        if ($externalMovements || $externalReturns || $externalChargeAttestations || $externalReminders || $externalEvidence || $externalInvites
            || $externalContacts || $externalDestinations || $externalRelationships) {
            throw ValidationException::withMessages(['account' => __('app.account_deletion_history_review')]);
        }

        if ($ownedWorkspaceRecords || $otherRecords || $otherPrivatePeople
            || $ownedOtherPrivatePeople || $otherMembers || $issuedShares) {
            throw ValidationException::withMessages(['account' => __('app.account_deletion_workspace_review')]);
        }
    }
}

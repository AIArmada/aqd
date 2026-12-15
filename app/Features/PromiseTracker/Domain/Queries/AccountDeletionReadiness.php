<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Domain\Enums\SupportAccessGrantStatus;
use App\Features\PromiseTracker\Domain\Enums\SupportCaseStatus;
use App\Features\PromiseTracker\Models\ActivityEntry;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportBatch;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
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

final class AccountDeletionReadiness
{
    /** @return list<string> */
    public function blockers(User $user, bool $lockAffectedProfiles = false, bool $disposeOwnedEvidence = false, bool $retainHistoricalAttribution = false): array
    {
        $userId = $user->getKey();
        if ($lockAffectedProfiles) {
            FinancialProfile::query()
                ->where(fn (Builder $profiles): Builder => $profiles
                    ->where('owner_user_id', $userId)
                    ->orWhereHas('members', fn (Builder $members): Builder => $members
                        ->where('user_id', $userId)
                        ->whereNotNull('accepted_at')
                        ->whereNull('revoked_at'))
                    ->orWhereHas('records.shares', fn (Builder $shares): Builder => $shares->where('created_by', $userId))
                    ->orWhereHas('invites', fn (Builder $invites): Builder => $invites->where('invited_by', $userId)))
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');
        }
        $ownedProfiles = FinancialProfile::query()->where('owner_user_id', $userId)->orderBy('id')->pluck('id');
        if ($lockAffectedProfiles) {
            $records = Record::query()->whereIn('profile_id', $ownedProfiles);
            (clone $records)->orderBy('id')->lockForUpdate()->pluck('id');
            Party::query()->whereIn('profile_id', $ownedProfiles)->orderBy('id')->lockForUpdate()->pluck('id');
            Obligation::query()->whereIn('record_id', $records->select('id'))->orderBy('id')->lockForUpdate()->pluck('id');
        }

        $ownedWorkspaceRecords = Record::query()->whereIn('profile_id', $ownedProfiles)
            ->where(fn (Builder $records): Builder => $records
                ->where('visibility', RecordVisibility::Shared->value)
                ->orWhereNull('created_by')
                ->orWhere('created_by', '!=', $userId))
            ->exists();
        $otherRecords = Record::query()->where('created_by', $userId)
            ->whereNotIn('profile_id', $ownedProfiles)
            ->when($retainHistoricalAttribution, fn (Builder $records): Builder => $records->where('visibility', RecordVisibility::Private->value))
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
        $issuedShares = RecordShare::query()->where('created_by', $userId)
            ->when($retainHistoricalAttribution, fn (Builder $shares): Builder => $shares
                ->whereHas('record', fn (Builder $records): Builder => $records->whereIn('profile_id', $ownedProfiles))
                ->where(fn (Builder $evidence): Builder => $evidence->whereNotNull('acknowledged_at')->orWhereNotNull('disputed_at')))
            ->exists();

        $externalActivity = ActivityEntry::query()->where('actor_user_id', $userId)->whereNotIn('profile_id', $ownedProfiles)->exists();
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
        $externalDestinations = PaymentDestination::query()->where(fn (Builder $destinations): Builder => $destinations->where('created_by', $userId)->orWhere('attested_by', $userId))
            ->whereHas('party', fn (Builder $parties): Builder => $parties->whereNotIn('profile_id', $ownedProfiles))->exists();
        $externalRelationships = PartyRelationship::query()->where('created_by', $userId)->whereNotIn('profile_id', $ownedProfiles)->exists();
        $ownedOtherHistory = ImportBatch::query()->whereIn('profile_id', $ownedProfiles)->where('created_by', '!=', $userId)->exists()
            || MoneyMovement::query()->where('recorded_by', '!=', $userId)
                ->whereHas('obligation.record', fn (Builder $records): Builder => $records->whereIn('profile_id', $ownedProfiles))->exists()
            || QuantityReturn::query()->where('recorded_by', '!=', $userId)
                ->whereHas('obligation.record', fn (Builder $records): Builder => $records->whereIn('profile_id', $ownedProfiles))->exists()
            || ObligationChargeTerm::query()->where('fixed_total_agreed_upfront_by', '!=', $userId)
                ->whereHas('obligation.record', fn (Builder $records): Builder => $records->whereIn('profile_id', $ownedProfiles))->exists()
            || Attachment::withTrashed()->where('recorded_by', '!=', $userId)->whereIn('profile_id', $ownedProfiles)->exists()
            || ActivityEntry::query()->where('actor_user_id', '!=', $userId)->whereIn('profile_id', $ownedProfiles)->exists()
            || Reminder::query()->where('created_by', '!=', $userId)
                ->whereHas('obligation.record', fn (Builder $records): Builder => $records->whereIn('profile_id', $ownedProfiles))->exists()
            || ProfileInvite::query()->where('invited_by', '!=', $userId)->whereIn('profile_id', $ownedProfiles)->exists()
            || PartyContact::query()->where('created_by', '!=', $userId)
                ->whereHas('party', fn (Builder $parties): Builder => $parties->whereIn('profile_id', $ownedProfiles))->exists()
            || PaymentDestination::query()->where(fn (Builder $destinations): Builder => $destinations->where('created_by', '!=', $userId)->orWhere('attested_by', '!=', $userId))
                ->whereHas('party', fn (Builder $parties): Builder => $parties->whereIn('profile_id', $ownedProfiles))->exists()
            || PartyRelationship::query()->where('created_by', '!=', $userId)->whereIn('profile_id', $ownedProfiles)->exists()
            || RecordShare::query()->where('created_by', '!=', $userId)
                ->whereHas('record', fn (Builder $records): Builder => $records->whereIn('profile_id', $ownedProfiles))->exists();
        $ownedSupportHistory = SupportCase::query()->whereIn('profile_id', $ownedProfiles)->exists()
            || SupportAuditEntry::query()->whereIn('profile_id', $ownedProfiles)->exists();
        $actorCases = SupportCase::query()->where(fn (Builder $cases): Builder => $cases
            ->where('opened_by', $userId)->orWhere('closed_by', $userId));
        $actorGrants = SupportAccessGrant::query()->where(fn (Builder $grants): Builder => $grants
            ->where('requested_by', $userId)->orWhere('approved_by', $userId)->orWhere('revoked_by', $userId));
        $liveSupportHistory = (clone $actorCases)->where('status', SupportCaseStatus::Open->value)->exists()
            || (clone $actorGrants)
                ->whereHas('supportCase', fn (Builder $cases): Builder => $cases->where('status', SupportCaseStatus::Open->value))
                ->whereIn('status', [SupportAccessGrantStatus::Pending->value, SupportAccessGrantStatus::Approved->value])
                ->whereNull('revoked_at')
                ->where(fn (Builder $grants): Builder => $grants->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->exists();
        $retainedSupportHistory = $actorCases->exists() || $actorGrants->exists()
            || SupportAuditEntry::query()->where('actor_id', $userId)->exists();
        $ownedStoredFiles = Attachment::query()->whereIn('profile_id', $ownedProfiles)->whereNotNull('disk_path')->exists();

        $blockers = [];
        if ($user->roles()->whereIn('name', User::STAFF_ROLES)->where('guard_name', 'web')->exists()) {
            $blockers[] = 'app.account_deletion_staff_review';
        }

        if ($ownedSupportHistory || $liveSupportHistory || (! $retainHistoricalAttribution && $retainedSupportHistory)) {
            $blockers[] = 'app.account_deletion_support_review';
        }

        if ($ownedStoredFiles && ! $disposeOwnedEvidence) {
            $blockers[] = 'app.account_deletion_evidence_review';
        }

        if ($ownedOtherHistory || (! $retainHistoricalAttribution && ($externalActivity || $externalMovements || $externalReturns || $externalChargeAttestations || $externalReminders || $externalEvidence || $externalInvites
            || $externalContacts || $externalDestinations || $externalRelationships))) {
            $blockers[] = 'app.account_deletion_history_review';
        }

        if ($ownedWorkspaceRecords || $otherRecords || $otherPrivatePeople
            || $ownedOtherPrivatePeople || $otherMembers || $issuedShares) {
            $blockers[] = 'app.account_deletion_workspace_review';
        }

        return $blockers;
    }
}

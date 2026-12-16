<?php

declare(strict_types=1);

namespace App\Features\Aqd\Actions\Profiles;

use App\Features\Aqd\Domain\Enums\MemberRole;
use App\Features\Aqd\Domain\Queries\AttachmentVisibilityQuery;
use App\Features\Aqd\Domain\Queries\DepartedWorkspaceQuery;
use App\Features\Aqd\Domain\Queries\ProfileExport;
use App\Features\Aqd\Domain\Queries\RecordVisibilityQuery;
use App\Features\Aqd\Models\ActivityEntry;
use App\Features\Aqd\Models\Attachment;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\ImportRow;
use App\Features\Aqd\Models\Instalment;
use App\Features\Aqd\Models\InstalmentAllocation;
use App\Features\Aqd\Models\MoneyMovement;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\ObligationShare;
use App\Features\Aqd\Models\Party;
use App\Features\Aqd\Models\PartyRelationship;
use App\Features\Aqd\Models\PlanAllocation;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\RecordParty;
use App\Features\Aqd\Models\RecordShare;
use App\Features\Aqd\Models\Reminder;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class RecoverPrivateWorkspace
{
    public function __construct(
        private DepartedWorkspaceQuery $departed,
        private RecordVisibilityQuery $visibility,
        private AttachmentVisibilityQuery $attachments,
        private ProfileExport $export,
        private ActivityLogger $activity,
    ) {}

    public function handle(User $user, string $membershipId): FinancialProfile
    {
        return DB::transaction(function () use ($user, $membershipId): FinancialProfile {
            $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $membership = $this->departed->forUser($user)->whereKey($membershipId)->firstOrFail();
            $source = FinancialProfile::query()->whereKey($membership->profile_id)->lockForUpdate()->firstOrFail();
            $this->departed->forUser($user)->whereKey($membershipId)->lockForUpdate()->firstOrFail();

            $recordIds = array_values($this->visibility->forDepartedCreator($source, $user)->orderBy('records.id')->lockForUpdate()->pluck('records.id')->map(static fn (mixed $id): string => (string) $id)->all());
            $partyIds = array_values(Party::query()->where('profile_id', $source->getKey())->where('private_owner_id', $user->getKey())
                ->orderBy('id')->lockForUpdate()->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
            if ($recordIds === [] && $partyIds === []) {
                throw ValidationException::withMessages(['recovery' => __('app.private_recovery_no_data')]);
            }
            if (count($recordIds) + count($partyIds) > ProfileExport::ROW_CAP) {
                throw ValidationException::withMessages(['recovery' => __('app.private_recovery_large')]);
            }

            $obligationIds = array_values(Obligation::query()->whereIn('record_id', $recordIds)->orderBy('id')->lockForUpdate()->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
            $movementIds = array_values(MoneyMovement::query()->whereIn('obligation_id', $obligationIds)->orderBy('id')->lockForUpdate()->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
            $instalmentIds = array_values(Instalment::query()->whereIn('obligation_id', $obligationIds)->orderBy('id')->lockForUpdate()->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
            Reminder::query()->whereIn('obligation_id', $obligationIds)->orderBy('id')->lockForUpdate()->get();
            RecordShare::query()->whereIn('record_id', $recordIds)->orderBy('id')->lockForUpdate()->get();

            $this->assertClosedGraph($source, $recordIds, $partyIds, $obligationIds, $movementIds, $instalmentIds);

            $activityIds = $this->export->forDepartedCreator()->activityIds($source, $user, $recordIds);
            $recordQuery = $this->visibility->withinIds($this->visibility->forDepartedCreator($source, $user), $recordIds)->select('records.id');
            $attachmentIds = array_values($this->attachments->forRecords($source, $recordQuery, false)->withTrashed()->orderBy('attachments.id')->lockForUpdate()->pluck('attachments.id')->map(static fn (mixed $id): string => (string) $id)->all());

            $destination = $user->financialProfiles()->create([
                'name' => __('app.private_recovery_workspace'),
                'base_currency' => $source->base_currency,
                'country_code' => $source->country_code,
                'timezone' => $source->timezone,
                'interest_free_mode' => $source->interest_free_mode,
                'show_hijri' => $source->show_hijri,
            ]);
            $destination->members()->forceCreate([
                'user_id' => $user->getKey(),
                'role' => MemberRole::Owner,
                'accepted_at' => now(),
            ]);

            foreach (array_chunk($attachmentIds, 500) as $ids) {
                Attachment::withTrashed()->where('profile_id', $source->getKey())->whereIn('id', $ids)->update(['profile_id' => $destination->getKey()]);
            }
            foreach (array_chunk($activityIds, 500) as $ids) {
                ActivityEntry::query()->where('profile_id', $source->getKey())->whereIn('id', $ids)->update(['profile_id' => $destination->getKey()]);
            }
            PartyRelationship::query()->where('profile_id', $source->getKey())->whereIn('from_party_id', $partyIds)
                ->whereIn('to_party_id', $partyIds)->update(['profile_id' => $destination->getKey()]);
            Party::query()->where('profile_id', $source->getKey())->whereIn('id', $partyIds)->update(['profile_id' => $destination->getKey()]);
            Record::query()->where('profile_id', $source->getKey())->whereIn('id', $recordIds)->update(['profile_id' => $destination->getKey()]);

            $this->activity->record($destination, $user, $destination, 'private_workspace_recovered', after: [
                'record_count' => count($recordIds),
                'party_count' => count($partyIds),
            ]);

            return $destination;
        }, attempts: 3);
    }

    /**
     * @param  list<string>  $recordIds
     * @param  list<string>  $partyIds
     * @param  list<string>  $obligationIds
     * @param  list<string>  $movementIds
     * @param  list<string>  $instalmentIds
     */
    private function assertClosedGraph(FinancialProfile $source, array $recordIds, array $partyIds, array $obligationIds, array $movementIds, array $instalmentIds): void
    {
        $crossRecordParties = RecordParty::query()->whereIn('record_id', $recordIds)->whereNotIn('party_id', $partyIds)->exists()
            || RecordParty::query()->whereIn('party_id', $partyIds)->whereNotIn('record_id', $recordIds)->exists();
        $crossObligationParties = ObligationShare::query()->whereIn('obligation_id', $obligationIds)->whereNotIn('party_id', $partyIds)->exists()
            || ObligationShare::query()->whereIn('party_id', $partyIds)->whereNotIn('obligation_id', $obligationIds)->exists();
        $crossRelationships = PartyRelationship::query()
            ->where(fn (Builder $query): Builder => $query->whereIn('from_party_id', $partyIds)->orWhereIn('to_party_id', $partyIds))
            ->where(fn (Builder $query): Builder => $query->whereNotIn('from_party_id', $partyIds)->orWhereNotIn('to_party_id', $partyIds)->orWhere('profile_id', '!=', $source->getKey()))
            ->exists();
        $crossOffsets = MoneyMovement::query()->whereIn('id', $movementIds)->whereNotNull('linked_movement_id')->whereNotIn('linked_movement_id', $movementIds)->exists()
            || MoneyMovement::query()->whereIn('linked_movement_id', $movementIds)->whereNotIn('id', $movementIds)->exists();
        $crossInstalments = InstalmentAllocation::query()->whereIn('instalment_id', $instalmentIds)->whereNotIn('money_movement_id', $movementIds)->exists()
            || InstalmentAllocation::query()->whereIn('money_movement_id', $movementIds)->whereNotIn('instalment_id', $instalmentIds)->exists();
        $crossShares = RecordShare::query()->whereIn('record_id', $recordIds)->where(fn (Builder $query): Builder => $query
            ->whereNull('revoked_at')
            ->orWhere(fn (Builder $disputed): Builder => $disputed->whereNotNull('disputed_obligation_id')->whereNotIn('disputed_obligation_id', $obligationIds)))->exists()
            || RecordShare::query()->whereIn('disputed_obligation_id', $obligationIds)->whereNotIn('record_id', $recordIds)->exists();
        $externalPlans = PlanAllocation::query()->whereIn('obligation_id', $obligationIds)->exists();
        $externalImports = ImportRow::query()->whereIn('suggested_obligation_id', $obligationIds)->orWhereIn('matched_movement_id', $movementIds)->exists();

        if ($crossRecordParties || $crossObligationParties || $crossRelationships || $crossOffsets || $crossInstalments || $crossShares || $externalPlans || $externalImports) {
            throw ValidationException::withMessages(['recovery' => __('app.private_recovery_linked')]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Obligations;

use App\Features\PromiseTracker\Actions\Data\SetObligationSharesData;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class SetObligationShares
{
    public function __construct(private readonly ActivityLogger $activityLogger) {}

    public function handle(User $user, Obligation $obligation, SetObligationSharesData $data): void
    {
        DB::transaction(function () use ($user, $obligation, $data): void {
            $record = Record::query()->whereKey($obligation->record_id)->lockForUpdate()->firstOrFail();
            $lockedObligation = Obligation::query()
                ->where('record_id', $record->getKey())
                ->whereKey($obligation->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedObligation->load('record.profile', 'shares');
            Gate::forUser($user)->authorize('recordMovement', $lockedObligation);

            if ($lockedObligation->subject_type !== SubjectType::Money) {
                throw ValidationException::withMessages(['shares' => __('promises.money_shares_only')]);
            }

            if ($data->shares !== [] && array_sum(array_column($data->shares, 'shareBps')) !== 10000) {
                throw ValidationException::withMessages(['shares' => __('promises.shares_sum_invalid')]);
            }

            $partyIds = array_column($data->shares, 'partyId');
            $profilePartyIds = Party::query()->inNamespace($record->visibility->partyOwnerId($user->getKey()))
                ->where('profile_id', $lockedObligation->record->profile_id)
                ->whereIn('id', $partyIds)
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            if (count($profilePartyIds) !== count($partyIds)) {
                throw ValidationException::withMessages(['shares' => __('promises.share_party_invalid')]);
            }

            $before = $lockedObligation->shares->map(static fn ($share): array => [
                'party_id' => $share->party_id,
                'share_bps' => $share->share_bps,
            ])->values()->all();
            $lockedObligation->shares()->delete();

            foreach ($data->shares as $share) {
                $lockedObligation->shares()->create([
                    'party_id' => $share['partyId'],
                    'share_bps' => $share['shareBps'],
                ]);
            }

            $after = $lockedObligation->shares()->orderBy('party_id')->get()->map(static fn ($share): array => [
                'party_id' => $share->party_id,
                'share_bps' => $share->share_bps,
            ])->values()->all();

            $this->activityLogger->record(
                $lockedObligation->record->profile,
                $user,
                $lockedObligation,
                'obligation_shares_updated',
                before: ['shares' => $before],
                after: ['shares' => $after],
            );
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Records;

use App\Features\PromiseTracker\Actions\Data\ResolveCounterpartyData;
use App\Features\PromiseTracker\Actions\Data\SetRecordVisibilityData;
use App\Features\PromiseTracker\Actions\Parties\ResolveCounterparty;
use App\Features\PromiseTracker\Domain\Enums\RecordVisibility;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\ActivityLogger;
use App\Features\PromiseTracker\Persistence\RecordWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class SetRecordVisibility
{
    public function __construct(private readonly ActivityLogger $activityLogger, private readonly ResolveCounterparty $resolveCounterparty, private readonly RecordWriteLock $writeLock) {}

    public function handle(User $user, Record $record, SetRecordVisibilityData $data): Record
    {
        $record->loadMissing('profile');
        Gate::forUser($user)->authorize('changeVisibility', $record);

        return DB::transaction(function () use ($user, $record, $data): Record {
            $locked = $this->writeLock->record((string) $record->getKey());
            $locked->loadMissing('profile');
            Gate::forUser($user)->authorize('changeVisibility', $locked);
            $before = $locked->visibility;
            if ($before === $data->visibility) {
                return $locked;
            }

            $this->movePartyLinks($locked, $user, $data->visibility);
            $locked->shares()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $locked->forceFill(['visibility' => $data->visibility])->save();
            $this->activityLogger->record(
                $locked->profile,
                $user,
                $locked,
                'record_visibility_changed',
                before: ['visibility' => $before->value],
                after: ['visibility' => $locked->visibility->value, 'share_links_revoked' => true],
            );

            return $locked->refresh();
        });
    }

    private function movePartyLinks(Record $record, User $user, RecordVisibility $visibility): void
    {
        $ownerId = $visibility->partyOwnerId($user->getKey());
        $links = $record->partyLinks()->with('party')->orderBy('id')->lockForUpdate()->get();
        $obligations = Obligation::query()->where('record_id', $record->getKey())->orderBy('id')->lockForUpdate()->get();
        $shares = $obligations->flatMap(fn (Obligation $obligation) => $obligation->shares()->with('party')->orderBy('id')->lockForUpdate()->get());
        $mapped = [];

        foreach (array_merge($links->all(), $shares->all()) as $link) {
            $party = $link->party;
            if (! $party instanceof Party) {
                throw ValidationException::withMessages(['visibility' => 'A participant is no longer available.']);
            }

            if (! isset($mapped[$party->getKey()])) {
                $destination = $this->resolveCounterparty->handle($record->profile, ResolveCounterpartyData::fromInput([
                    'name' => $party->display_name,
                    'kind' => $party->kind->value,
                ]), $ownerId);
                if ($destination->kind !== $party->kind || in_array($destination->getKey(), $mapped, true)) {
                    throw ValidationException::withMessages(['visibility' => 'Participant identities conflict in the destination directory.']);
                }
                $mapped[$party->getKey()] = $destination->getKey();
            }

            $link->forceFill(['party_id' => $mapped[$party->getKey()]])->save();
        }
    }
}

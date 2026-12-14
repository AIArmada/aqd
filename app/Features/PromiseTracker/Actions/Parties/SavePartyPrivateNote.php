<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Actions\Parties;

use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\PartyPrivateNote;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final readonly class SavePartyPrivateNote
{
    public function handle(User $user, Party $party, string $note): void
    {
        $note = $this->validatedNote($note);
        Gate::forUser($user)->authorize('view', $party);

        DB::transaction(function () use ($user, $party, $note): void {
            $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $profile = FinancialProfile::query()->whereKey($party->profile_id)->lockForUpdate()->firstOrFail();
            $party = Party::query()->whereKey($party->getKey())->where('profile_id', $profile->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('view', $party);
            $identity = ['party_id' => $party->getKey(), 'user_id' => $user->getKey()];

            if ($note === '') {
                PartyPrivateNote::query()->where($identity)->delete();

                return;
            }

            PartyPrivateNote::query()->updateOrCreate($identity, ['party_label' => $party->display_name, 'note' => $note]);
        });
    }

    public function updateOwned(User $user, string $noteId, string $note): void
    {
        abort_unless(Str::isUuid($noteId), 404);
        $note = $this->validatedNote($note);

        DB::transaction(function () use ($user, $noteId, $note): void {
            $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $ownedNote = PartyPrivateNote::query()->where('user_id', $user->getKey())->whereKey($noteId)->lockForUpdate()->firstOrFail();
            if ($note === '') {
                $ownedNote->delete();

                return;
            }

            $ownedNote->update(['note' => $note]);
        });
    }

    private function validatedNote(string $note): string
    {
        $note = trim($note);
        Validator::make(['privateNote' => $note], ['privateNote' => ['nullable', 'string', 'max:4000']])->validate();

        return $note;
    }
}

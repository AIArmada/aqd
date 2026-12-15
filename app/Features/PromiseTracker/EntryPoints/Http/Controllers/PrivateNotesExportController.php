<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Models\PartyPrivateNote;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Http\JsonResponse;

final class PrivateNotesExportController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $user = request()->user();
        abort_unless($user instanceof User, 401);

        $noteBytes = (int) PartyPrivateNote::query()->where('user_id', $user->getKey())
            ->selectRaw('coalesce(sum(octet_length(note)), 0) + count(*) * 256 as export_bytes')->value('export_bytes');
        abort_if($noteBytes > 16777216, 422, __('promises.export_too_large'));

        $notes = PartyPrivateNote::query()->where('user_id', $user->getKey())->orderBy('id')->get()
            ->map(static fn (PartyPrivateNote $note): array => [
                'party_id' => $note->party_id,
                'party_label' => $note->party_label,
                'note' => $note->note,
                'updated_at' => $note->updated_at?->toIso8601String(),
            ])->values()->all();

        return response()->json(['notes' => $notes], headers: [
            'Content-Disposition' => 'attachment; filename="ipromise-private-notes.json"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Parties\SavePartyPrivateNote;
use App\Features\PromiseTracker\Models\PartyPrivateNote;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class PrivateNotesController extends Controller
{
    public function index(): View
    {
        $user = request()->user();
        abort_unless($user instanceof User, 401);

        return view('settings.private-notes', [
            'notes' => PartyPrivateNote::query()->where('user_id', $user->getKey())->latest('updated_at')->orderBy('id')->paginate(20),
        ]);
    }

    public function update(string $note, SavePartyPrivateNote $save): RedirectResponse
    {
        $user = request()->user();
        abort_unless($user instanceof User, 401);
        try {
            $validated = request()->validate(['note' => ['present', 'nullable', 'string']]);
            $save->updateOwned($user, $note, (string) ($validated['note'] ?? ''));
        } catch (ValidationException $exception) {
            return redirect()->route('private-notes.index')->withErrors($exception->errors());
        }

        return redirect()->route('private-notes.index')->with('private-note-saved', true);
    }
}

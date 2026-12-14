<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Domain\Queries\PartyStatement;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\Gate;
use OverflowException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class PartyStatementController extends Controller
{
    public function __invoke(FinancialProfile $profile, Party $party, PartyStatement $statement): StreamedResponse
    {
        abort_unless($party->profile_id === $profile->getKey() && Gate::allows('view', $party), 404);
        $viewer = request()->user();
        abort_unless($viewer instanceof User, 401);

        $handle = fopen('php://temp', 'w+');
        if ($handle === false) {
            throw new RuntimeException('The statement stream could not be opened.');
        }

        try {
            $statement->write($party, $viewer, $handle);
            rewind($handle);
        } catch (OverflowException) {
            fclose($handle);
            abort(422, __('promises.export_too_large'));
        } catch (Throwable $exception) {
            fclose($handle);

            throw $exception;
        }

        return response()->streamDownload(static function () use ($handle): void {
            try {
                fpassthru($handle);
            } finally {
                fclose($handle);
            }
        }, 'ipromise-relationship-statement.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}

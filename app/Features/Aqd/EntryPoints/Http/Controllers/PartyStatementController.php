<?php

declare(strict_types=1);

namespace App\Features\Aqd\EntryPoints\Http\Controllers;

use App\Features\Aqd\Domain\Queries\PartyStatement;
use App\Features\Aqd\Domain\Queries\PartyStatementPdf;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\Party;
use App\Features\Aqd\Models\User;
use Illuminate\Support\Facades\Gate;
use OverflowException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class PartyStatementController extends Controller
{
    public function pdf(FinancialProfile $profile, Party $party, PartyStatementPdf $statement): Response
    {
        abort_unless($party->profile_id === $profile->getKey() && Gate::allows('view', $party), 404);
        $viewer = request()->user();
        abort_unless($viewer instanceof User, 401);

        return response($statement->render($party, $viewer), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="aqd-relationship-statement.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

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
            abort(422, __('records.export_too_large'));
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
        }, 'aqd-relationship-statement.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}

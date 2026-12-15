<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Data\CaptureItemData;
use App\Features\PromiseTracker\Actions\Imports\CreateCaptureItem;
use App\Features\PromiseTracker\Domain\Enums\QuarantineStatus;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\ImportRow;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Persistence\SubmissionKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CaptureStoreController extends Controller
{
    public function store(Request $request, FinancialProfile $profile, CreateCaptureItem $createCaptureItem, SubmissionKeys $submissions): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('createObligation', $profile);

        $data = CaptureItemData::fromInput($request->all());
        $header = $request->header('X-Submission-Key');
        $key = is_string($header) && $header !== '' ? trim($header) : null;

        $result = DB::transaction(fn (): ImportRow|array => $submissions->run(
            $user,
            $profile,
            'capture_offline',
            $key,
            $request->all(),
            fn (): ImportRow => $createCaptureItem->handle($user, $profile, $data),
            fn (ImportRow $row): array => $this->present($row),
            fn (array $stored): array => $stored,
        ));

        $presented = $result instanceof ImportRow ? $this->present($result) : $result;

        return response()->json($presented, 201);
    }

    public function original(Request $request, FinancialProfile $profile, string $row): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('createObligation', $profile);
        $captureRow = ImportRow::query()
            ->whereKey($row)
            ->whereNotNull('original_path')
            ->whereHas('batch', fn (Builder $query): Builder => $query->where('profile_id', $profile->getKey())->where('created_by', $user->getKey()))
            ->firstOrFail();
        $originalPath = $captureRow->original_path;
        abort_unless($captureRow->original_quarantine_status === QuarantineStatus::ScanClean, 404);
        abort_unless($originalPath !== null && Storage::disk('private')->exists($originalPath), 404);

        return Storage::disk('private')->download($originalPath, 'capture-original', [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, mixed> */
    private function present(ImportRow $row): array
    {
        return [
            'id' => $row->getKey(),
            'status' => $row->status->value,
            'unknown_fields' => $row->unknown_fields ?? [],
            'confidence_bps' => $row->confidence_bps,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers\HttpApi\V1;

use App\Features\PromiseTracker\Actions\Data\CreatePromiseData;
use App\Features\PromiseTracker\Actions\Data\RecordMovementData;
use App\Features\PromiseTracker\Actions\Money\RecordMoneyMovement;
use App\Features\PromiseTracker\Actions\Records\CreatePromise;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;
use App\Features\PromiseTracker\Domain\Queries\OutstandingBalance;
use App\Features\PromiseTracker\Domain\Queries\RecordVisibilityQuery;
use App\Features\PromiseTracker\Models\FinancialProfile;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class PromiseController
{
    public function index(Request $request, OutstandingBalance $outstandingBalance, RecordVisibilityQuery $recordVisibilityQuery): JsonResponse
    {
        $profile = $this->profile($request);
        $user = $this->user($request);
        $records = $recordVisibilityQuery->forProfile($profile, $user)
            ->where('is_archived', false)
            ->with(['partyLinks' => function (Relation $query): void {
                $query->where('role', PartyRole::Counterparty->value)->with('party');
            }, 'obligations'])
            ->latest()
            ->get();

        $balances = $outstandingBalance->forObligations(
            $records->flatMap(static fn (Record $record) => $record->obligations)
                ->filter(static fn (Obligation $obligation): bool => $obligation->subject_type === SubjectType::Money)
                ->values(),
        );

        return response()->json(['data' => $records->map(fn (Record $record): array => $this->recordPayload($record, $balances))->values()]);
    }

    public function store(Request $request, CreatePromise $createPromise): JsonResponse
    {
        $profile = $this->profile($request);
        $user = $this->user($request);
        $record = $createPromise->handle($user, $profile, CreatePromiseData::fromInput($request->all(), (string) $profile->base_currency), $this->submissionKey($request));

        return response()->json(['data' => ['id' => $record->getKey(), 'title' => $record->title, 'visibility' => $record->visibility->value]], 201);
    }

    public function storeMovement(Request $request, Obligation $obligation, RecordMoneyMovement $recordMoneyMovement, OutstandingBalance $outstandingBalance): JsonResponse
    {
        $profile = $this->profile($request);
        $user = $this->user($request);
        $obligation->loadMissing('record.profile');
        abort_unless($obligation->record->profile->is($profile) && Gate::forUser($user)->allows('view', $obligation->record), 404);
        $obligation->loadMissing('moneySubject');
        abort_unless($obligation->subject_type === SubjectType::Money && $obligation->moneySubject !== null, 422);
        $currency = (string) $obligation->moneySubject->currency;
        $data = RecordMovementData::settlementFromInput($request->all(), $currency, today($profile->timezone)->toDateString());
        $movement = $recordMoneyMovement->handle($user, $obligation, $data, $this->submissionKey($request));

        return response()->json(['data' => ['id' => $movement->getKey(), 'balance' => $outstandingBalance->forObligation($obligation->refresh())]], 201);
    }

    private function submissionKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        if ($key === null || trim($key) === '') {
            throw ValidationException::withMessages(['submission' => __('promises.submission_key_required')]);
        }

        $key = trim($key);
        if (strlen($key) > 64) {
            throw ValidationException::withMessages(['submission' => __('promises.submission_key_invalid')]);
        }

        return $key;
    }

    private function profile(Request $request): FinancialProfile
    {
        $profile = $request->attributes->get('api_profile');
        abort_unless($profile instanceof FinancialProfile, 401);

        return $profile;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /**
     * @param  array<string, array<string, int>>  $balances
     * @return array{id: mixed, title: string, visibility: string, note: string|null, parts: Collection<int, array{id: mixed, direction: string, subject_type: string, status: string, balances: array<string, int>}>}
     */
    private function recordPayload(Record $record, array $balances): array
    {
        return [
            'id' => $record->getKey(),
            'title' => $record->title,
            'visibility' => $record->visibility->value,
            'note' => $record->note,
            'parts' => $record->obligations
                ->map(fn (Obligation $obligation): array => $this->obligationPayload($obligation, $balances))
                ->values(),
        ];
    }

    /**
     * @param  array<string, array<string, int>>  $balances
     * @return array{id: mixed, direction: string, subject_type: string, status: string, balances: array<string, int>}
     */
    private function obligationPayload(Obligation $obligation, array $balances): array
    {
        return [
            'id' => $obligation->getKey(),
            'direction' => $obligation->direction->value,
            'subject_type' => $obligation->subject_type->value,
            'status' => $obligation->status->value,
            'balances' => $obligation->subject_type === SubjectType::Money ? ($balances[(string) $obligation->getKey()] ?? []) : [],
        ];
    }
}

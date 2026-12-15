<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Continuity\RequestLegacyAccess;
use App\Features\PromiseTracker\Actions\Continuity\VerifyLegacyAccessRequest;
use App\Features\PromiseTracker\Actions\Data\LegacyAccessRequestData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Domain\Attachments\AttachmentDownloadPolicy;
use App\Features\PromiseTracker\Domain\Attachments\AttachmentDownloadPolicy;
use App\Features\PromiseTracker\Domain\Enums\LegacyAccessStatus;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Queries\AttachmentVisibilityQuery;
use App\Features\PromiseTracker\Domain\Queries\MoneyBalanceQuery;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\LegacyAccessRequest;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\TrustedContact;
use Illuminate\Contracts\View\View as ViewResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class LegacyHandoverController extends Controller
{
    public function requestForm(string $contact): ViewResponse
    {
        $trustedContact = TrustedContact::query()->whereKey($contact)->firstOrFail();
        abort_unless($trustedContact->reviewIsCurrent(), 403);

        return View::make('legacy.request', ['contact' => $trustedContact]);
    }

    public function submitRequest(string $contact, Request $request, RequestLegacyAccess $requestLegacyAccess): RedirectResponse
    {
        $trustedContact = TrustedContact::query()->whereKey($contact)->firstOrFail();
        $created = $requestLegacyAccess->handle($trustedContact, LegacyAccessRequestData::fromInput($request->all()));
        session(['legacy_access_request_id' => $created->getKey()]);

        return redirect()->route('legacy.status', ['request' => $created->getKey()])->with('legacy-message', __('legacy.code_sent'));
    }

    public function status(string $request): ViewResponse
    {
        $accessRequest = LegacyAccessRequest::query()->whereKey($request)->with(['trustedContact', 'profile'])->firstOrFail();
        $this->expireIfNeeded($accessRequest);
        $sessionMatches = session('legacy_access_request_id') === $accessRequest->getKey();

        return View::make('legacy.status', [
            'request' => $accessRequest,
            'status' => $accessRequest->effectiveStatus(),
            'sessionMatches' => $sessionMatches,
        ]);
    }

    public function verify(string $request, Request $httpRequest, VerifyLegacyAccessRequest $verify): RedirectResponse
    {
        $accessRequest = LegacyAccessRequest::query()->whereKey($request)->firstOrFail();
        abort_unless(session('legacy_access_request_id') === $accessRequest->getKey(), 403);
        $verify->handle($accessRequest, ShareVerificationData::fromInput($httpRequest->all()));
        session(['legacy_access_request_id' => $accessRequest->getKey()]);

        return redirect()->route('legacy.status', ['request' => $accessRequest->getKey()]);
    }

    public function handover(string $request, MoneyBalanceQuery $moneyBalanceQuery): ViewResponse
    {
        $accessRequest = $this->authorizedRequest($request);
        $profile = $accessRequest->profile;

        $markedRecordIds = Record::query()
            ->where('profile_id', $profile->getKey())
            ->where('is_handover_shared', true)
            ->select('records.id');

        $evidence = app(AttachmentVisibilityQuery::class)
            ->forRecords($profile, clone $markedRecordIds, false)
            ->where('attachments.is_shared', true)
            ->whereIn('attachments.quarantine_status', ['signature_checked', 'scan_clean'])
            ->latest('attachments.created_at')
            ->limit(1000)
            ->get()
            ->filter(static fn (Attachment $file): bool => app(AttachmentDownloadPolicy::class)->canDownload($file))
            ->values();

        $records = [];
        $truncated = false;
        $movementCount = 0;
        $recordQuery = Record::query()
            ->where('profile_id', $profile->getKey())
            ->where('is_handover_shared', true)
            ->with(['partyLinks.party', 'obligations.moneySubject'])
            ->orderBy('records.id');

        foreach ($recordQuery->lazyById(100) as $record) {
            $obligationIds = array_values(array_map(static fn (mixed $id): string => (string) $id, $record->obligations->modelKeys()));
            $balances = $moneyBalanceQuery->forObligations($obligationIds);
            $obligations = [];
            foreach ($record->obligations as $obligation) {
                if ($truncated) {
                    break;
                }
                $movements = [];
                foreach ($obligation->moneyMovements()
                    ->where('status', MovementStatus::Confirmed->value)
                    ->orderBy('money_movements.occurred_on')
                    ->orderBy('money_movements.id')
                    ->lazy(500) as $movement) {
                    $movementCount++;
                    if ($movementCount > 50_000) {
                        $truncated = true;
                        break;
                    }
                    $movements[] = [
                        'entry' => $movement->entry->value,
                        'amount_minor' => $movement->amount_minor,
                        'currency' => $movement->currency,
                        'occurred_on' => $movement->occurred_on->format('d M Y'),
                    ];
                }
                $lastConfirmed = $movements === [] ? null : array_last($movements)['occurred_on'];
                $obligations[] = [
                    'title' => $obligation->title,
                    'direction' => $obligation->direction->value,
                    'status' => $obligation->status->value,
                    'due_on' => $obligation->due_on?->format('d M Y'),
                    'currency' => $obligation->moneySubject?->currency,
                    'balance' => $balances[(string) $obligation->getKey()] ?? [],
                    'last_confirmed_on' => $lastConfirmed,
                    'movements' => $movements,
                ];
            }
            $records[] = [
                'title' => $record->title,
                'is_archived' => $record->is_archived,
                'guarantors' => $record->partyLinks->where('role', PartyRole::Guarantor)->map(fn ($link): ?string => $link->party?->display_name)->filter()->values()->all(),
                'obligations' => $obligations,
            ];
            if ($truncated) {
                break;
            }
        }

        return View::make('legacy.handover', [
            'request' => $accessRequest,
            'truncated' => $truncated,
            'records' => $records,
            'evidence' => $evidence->map(static fn (Attachment $file): array => [
                'id' => $file->getKey(),
                'category' => $file->category,
                'provenance' => $file->provenance,
                'created_at' => $file->created_at->format('d M Y'),
            ])->values()->all(),
        ]);
    }

    public function evidence(string $request, string $attachment): RedirectResponse|StreamedResponse
    {
        $accessRequest = $this->authorizedRequest($request);
        $file = Attachment::query()
            ->whereKey($attachment)
            ->where('profile_id', $accessRequest->financial_profile_id)
            ->where('is_shared', true)
            ->whereIn('quarantine_status', ['signature_checked', 'scan_clean'])
            ->firstOrFail();
        abort_unless(app(AttachmentDownloadPolicy::class)->canDownload($file), 404);

        $parent = $file->attachable;
        $recordId = match (true) {
            $parent instanceof Record => $parent->getKey(),
            $parent instanceof Obligation => $parent->record_id,
            $parent instanceof MoneyMovement => $parent->obligation->record_id,
            $parent instanceof QuantityReturn => $parent->obligation->record_id,
            default => null,
        };
        abort_unless(is_string($recordId) && Record::query()->whereKey($recordId)->where('is_handover_shared', true)->exists(), 404);

        if ($file->link_url !== null) {
            return redirect()->away($file->link_url)
                ->header('Cache-Control', 'private, no-store')
                ->header('Referrer-Policy', 'no-referrer');
        }

        abort_unless($file->disk_path !== null && Storage::disk('private')->exists($file->disk_path), 404);
        $extension = pathinfo($file->original_name, PATHINFO_EXTENSION);

        return Storage::disk('private')->download(
            $file->disk_path,
            $extension === '' ? 'evidence' : 'evidence.'.$extension,
            [
                'Content-Type' => $file->mime ?? 'application/octet-stream',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    private function authorizedRequest(string $request): LegacyAccessRequest
    {
        $accessRequest = LegacyAccessRequest::query()->whereKey($request)->with(['trustedContact', 'profile'])->firstOrFail();
        $this->expireIfNeeded($accessRequest);
        abort_unless(session('legacy_access_request_id') === $accessRequest->getKey(), 403);
        abort_unless($accessRequest->effectiveStatus() === LegacyAccessStatus::Approved, 403);
        abort_unless($accessRequest->trustedContact->reviewIsCurrent(), 403);

        return $accessRequest;
    }

    private function expireIfNeeded(LegacyAccessRequest $request): void
    {
        if ($request->effectiveStatus() === LegacyAccessStatus::Expired && $request->status === LegacyAccessStatus::Approved) {
            $request->forceFill(['status' => LegacyAccessStatus::Expired])->save();
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Data\AcknowledgeShareData;
use App\Features\PromiseTracker\Actions\Data\CreateRecordProposalData;
use App\Features\PromiseTracker\Actions\Data\DisputeShareData;
use App\Features\PromiseTracker\Actions\Data\LinkShareAccountData;
use App\Features\PromiseTracker\Actions\Data\ReportSharePaymentData;
use App\Features\PromiseTracker\Actions\Data\ShareProposalResponseData;
use App\Features\PromiseTracker\Actions\Data\ShareVerificationData;
use App\Features\PromiseTracker\Actions\Exports\ReadSnapshot;
use App\Features\PromiseTracker\Actions\Shares\AcknowledgeShare;
use App\Features\PromiseTracker\Actions\Shares\CounterShareProposal;
use App\Features\PromiseTracker\Actions\Shares\DisputeShare;
use App\Features\PromiseTracker\Actions\Shares\LinkShareAccount;
use App\Features\PromiseTracker\Actions\Shares\ReportSharePayment;
use App\Features\PromiseTracker\Actions\Shares\RequestShareVerification;
use App\Features\PromiseTracker\Actions\Shares\RespondToShareProposal;
use App\Features\PromiseTracker\Actions\Shares\UnlinkShareAccount;
use App\Features\PromiseTracker\Actions\Shares\VerifyShareVerification;
use App\Features\PromiseTracker\Domain\Attachments\AttachmentDownloadPolicy;
use App\Features\PromiseTracker\Domain\Enums\ProposalStatus;
use App\Features\PromiseTracker\Domain\Queries\RecordShareView;
use App\Features\PromiseTracker\Models\Attachment;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\QuantityReturn;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordProposal;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Contracts\View\View as ViewResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class RecordShareController extends Controller
{
    public function show(string $token, RecordShareView $shareView, ReadSnapshot $snapshot): ViewResponse
    {
        [$shareId, $data] = $snapshot->run(function () use ($token, $shareView): array {
            $share = $this->shareForToken($token);
            $this->setShareLocale($share, request()->query('lang'));

            return [$share->getKey(), $shareView->forShare($share)];
        });

        abort_unless(RecordShare::query()->whereKey($shareId)->active()->exists(), 404);

        RecordShare::query()->whereKey($shareId)->update([
            'last_accessed_at' => now(),
            'access_count' => DB::raw('access_count + 1'),
        ]);

        return View::make('shares.show', $data);
    }

    public function acknowledge(string $token, Request $request, AcknowledgeShare $acknowledgeShare): RedirectResponse
    {
        $share = $this->shareForToken($token);
        $locale = $this->setShareLocale($share, $request->query('lang'));
        $acknowledgeShare->handle($share, AcknowledgeShareData::fromInput($request->all()));

        return redirect()->route('shares.show', $this->showParameters($token, $locale, $request))->with('share-message', __('share.acknowledgement_recorded'));
    }

    public function dispute(string $token, Request $request, DisputeShare $disputeShare): RedirectResponse
    {
        $share = $this->shareForToken($token);
        $locale = $this->setShareLocale($share, $request->query('lang'));
        $disputeShare->handle($share, DisputeShareData::fromInput($request->all()));

        return redirect()->route('shares.show', $this->showParameters($token, $locale, $request))->with('share-message', __('share.dispute_recorded'));
    }

    public function requestVerification(string $token, Request $request, RequestShareVerification $requestVerification): RedirectResponse
    {
        $share = $this->shareForToken($token);
        $locale = $this->setShareLocale($share, $request->query('lang'));
        $requestVerification->handle($share);

        return redirect()->route('shares.show', $this->showParameters($token, $locale, $request))->with('share-message', __('share.verification_code_sent'));
    }

    public function verifyVerification(string $token, Request $request, VerifyShareVerification $verifyShareVerification): RedirectResponse
    {
        $share = $this->shareForToken($token);
        $locale = $this->setShareLocale($share, $request->query('lang'));
        $verifyShareVerification->handle($share, ShareVerificationData::fromInput($request->all()));

        return redirect()->route('shares.show', $this->showParameters($token, $locale, $request))->with('share-message', __('share.verification_confirmed'));
    }

    public function respondProposal(string $token, string $proposal, Request $request, RespondToShareProposal $respond): RedirectResponse
    {
        $share = $this->shareForToken($token);
        $locale = $this->setShareLocale($share, $request->query('lang'));
        $recordProposal = RecordProposal::query()->where('record_id', $share->record_id)->whereKey($proposal)->firstOrFail();
        $response = (string) $request->input('response', 'accept');
        $responded = $respond->handle($share, $recordProposal, ShareProposalResponseData::fromInput($request->all()), $response);

        $message = match (true) {
            $response === 'decline' => __('share.proposal_declined'),
            $responded->effectiveStatus() === ProposalStatus::Sent => __('share.settlement_awaiting_consent'),
            default => __('share.proposal_accepted'),
        };

        return redirect()->route('shares.show', $this->showParameters($token, $locale, $request))->with('share-message', $message);
    }

    public function counterProposal(string $token, string $proposal, Request $request, CounterShareProposal $counter): RedirectResponse
    {
        $share = $this->shareForToken($token);
        $locale = $this->setShareLocale($share, $request->query('lang'));
        $recordProposal = RecordProposal::query()->where('record_id', $share->record_id)->whereKey($proposal)->firstOrFail();
        $input = $request->all();
        $input['send'] = true;
        $counter->handle($share, $recordProposal, ShareProposalResponseData::fromInput($input), CreateRecordProposalData::fromInput($input));

        return redirect()->route('shares.show', $this->showParameters($token, $locale, $request))->with('share-message', __('share.proposal_countered'));
    }

    public function reportPayment(string $token, Request $request, ReportSharePayment $reportPayment): RedirectResponse
    {
        $share = $this->shareForToken($token);
        $locale = $this->setShareLocale($share, $request->query('lang'));
        $submissionKey = $request->input('submission_key');
        if (! is_string($submissionKey) || trim($submissionKey) === '' || strlen($submissionKey) > 64) {
            throw ValidationException::withMessages(['submission' => __('promises.submission_key_required')]);
        }
        $reportPayment->handle($share, ReportSharePaymentData::fromInput($request->all()), trim($submissionKey));

        return redirect()->route('shares.show', $this->showParameters($token, $locale, $request))->with('share-message', __('share.payment_reported'));
    }

    public function linkAccount(string $token, Request $request, LinkShareAccount $linkShareAccount): RedirectResponse
    {
        $share = $this->shareForToken($token);
        $locale = $this->setShareLocale($share, $request->query('lang'));
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $linkShareAccount->handle($user, $share, LinkShareAccountData::fromInput($request->all()));

        return redirect()->route('shares.show', $this->showParameters($token, $locale, $request))->with('share-message', __('share.account_linked'));
    }

    public function unlinkAccount(string $token, Request $request, UnlinkShareAccount $unlinkShareAccount): RedirectResponse
    {
        $share = $this->shareForToken($token);
        $locale = $this->setShareLocale($share, $request->query('lang'));
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $unlinkShareAccount->handle($user, $share);

        return redirect()->route('shares.show', $this->showParameters($token, $locale, $request))->with('share-message', __('share.account_unlinked'));
    }

    public function evidence(string $token, string $attachment, Request $request): RedirectResponse|StreamedResponse
    {
        $share = $this->shareForToken($token);
        $this->setShareLocale($share, $request->query('lang'));
        $record = $share->record;

        $file = Attachment::query()
            ->whereKey($attachment)
            ->where('profile_id', $record->profile_id)
            ->where('is_shared', true)
            ->whereIn('quarantine_status', ['signature_checked', 'scan_clean'])
            ->firstOrFail();

        abort_unless(app(AttachmentDownloadPolicy::class)->canDownload($file), 404);
        abort_unless($this->attachmentBelongsToRecord($file, $record), 404);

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

    private function attachmentBelongsToRecord(Attachment $file, Record $record): bool
    {
        $parent = $file->attachable;
        if ($parent instanceof Record) {
            return $parent->getKey() === $record->getKey();
        }
        if ($parent instanceof Obligation) {
            return $parent->record_id === $record->getKey();
        }
        if ($parent instanceof MoneyMovement) {
            return $parent->obligation->record_id === $record->getKey();
        }
        if ($parent instanceof QuantityReturn) {
            return $parent->obligation->record_id === $record->getKey();
        }

        return false;
    }

    private function shareForToken(string $token): RecordShare
    {
        $share = RecordShare::query()
            ->where('token_hash', hash('sha256', $token))
            ->active()
            ->firstOrFail();

        return $share->load([
            'record.profile.owner',
            'record.partyLinks.party',
            'record.obligations.moneySubject',
            'record.obligations.chargeTerms',
        ]);
    }

    /** @return array<string, string> */
    private function showParameters(string $token, string $locale, Request $request): array
    {
        $parameters = ['token' => $token];
        if ($locale !== 'en' || $request->query('lang') !== null) {
            $parameters['lang'] = $locale;
        }

        return $parameters;
    }

    private function setShareLocale(RecordShare $share, mixed $requestedLocale): string
    {
        $ownerLocale = $share->record->profile->owner->locale;
        $locale = is_string($requestedLocale) && in_array($requestedLocale, ['en', 'ms'], true)
            ? $requestedLocale
            : (in_array($ownerLocale, ['en', 'ms'], true) ? $ownerLocale : 'en');
        App::setLocale($locale);

        return $locale;
    }
}

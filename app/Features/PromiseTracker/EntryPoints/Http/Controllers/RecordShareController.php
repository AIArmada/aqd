<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Http\Controllers;

use App\Features\PromiseTracker\Actions\Data\AcknowledgeShareData;
use App\Features\PromiseTracker\Actions\Data\DisputeShareData;
use App\Features\PromiseTracker\Actions\Exports\ReadSnapshot;
use App\Features\PromiseTracker\Actions\Shares\AcknowledgeShare;
use App\Features\PromiseTracker\Actions\Shares\DisputeShare;
use App\Features\PromiseTracker\Domain\Queries\RecordShareView;
use App\Features\PromiseTracker\Models\RecordShare;
use Illuminate\Contracts\View\View as ViewResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\View;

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

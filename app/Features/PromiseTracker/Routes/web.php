<?php

declare(strict_types=1);

use App\Features\PromiseTracker\EntryPoints\Http\Controllers\AcceptInvitationController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\AttachmentController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\BillingWebhookController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\CaptureStoreController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\HandoverPackageController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\LegacyHandoverController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\LocaleController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\PartyStatementController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\PrivateImportsExportController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\PrivateNotesController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\PrivateNotesExportController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\ProfileExportController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\RecordShareController;
use App\Features\PromiseTracker\EntryPoints\Http\Controllers\StaffMfaChallengeController;
use App\Features\PromiseTracker\EntryPoints\Livewire\ExchangeRates\Index as ExchangeRatesIndex;
use App\Features\PromiseTracker\EntryPoints\Livewire\Imports\Index as ImportsIndex;
use App\Features\PromiseTracker\EntryPoints\Livewire\Members\Index as MembersIndex;
use App\Features\PromiseTracker\EntryPoints\Livewire\Notifications\NotificationCenter;
use App\Features\PromiseTracker\EntryPoints\Livewire\Parties\Index as PeopleIndex;
use App\Features\PromiseTracker\EntryPoints\Livewire\Parties\Show as PartyShow;
use App\Features\PromiseTracker\EntryPoints\Livewire\Plans\Index as PlansIndex;
use App\Features\PromiseTracker\EntryPoints\Livewire\Plans\Show as PlansShow;
use App\Features\PromiseTracker\EntryPoints\Livewire\Profiles\Memberships as ProfileMemberships;
use App\Features\PromiseTracker\EntryPoints\Livewire\Profiles\Settings as ProfileSettings;
use App\Features\PromiseTracker\EntryPoints\Livewire\Profiles\Tokens as ProfileTokens;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Create as CreatePromise;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Index as PromisesIndex;
use App\Features\PromiseTracker\EntryPoints\Livewire\Promises\Show as ShowPromise;
use App\Features\PromiseTracker\EntryPoints\Livewire\Today\Index as TodayIndex;
use App\Features\PromiseTracker\Models\User;
use App\Features\PromiseTracker\Services\ProfileAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;

Route::post('webhooks/billing', [BillingWebhookController::class, 'store'])
    ->middleware('throttle:60,1')
    ->name('billing.webhook');

Route::middleware('web')->prefix('/')->group(function (): void {
    Route::name('home')->group(function (): void {
        Route::get('/', function () {
            $user = auth()->user();
            if (! $user instanceof User) {
                return view('welcome');
            }

            $profile = app(ProfileAccess::class)->accessibleProfiles($user)->firstOrFail();

            return redirect()->route('today.index', ['profile' => $profile]);
        });
    });

    Route::name('legal.')->prefix('legal')->group(function (): void {
        Route::view('privacy', 'legal.page', ['page' => 'privacy'])->name('privacy');
        Route::view('terms', 'legal.page', ['page' => 'terms'])->name('terms');
        Route::view('retention', 'legal.page', ['page' => 'retention'])->name('retention');
        Route::view('deletion', 'legal.page', ['page' => 'deletion'])->name('deletion');
    });

    Route::middleware(['auth:web', 'verified'])->prefix('staff/mfa')->name('staff.mfa.')->group(function (): void {
        Route::get('challenge', [StaffMfaChallengeController::class, 'show'])->name('challenge');
        Route::post('challenge', [StaffMfaChallengeController::class, 'verify'])->middleware('throttle:10,1')->name('verify');
    });

    Route::name('locale.')->group(function (): void {
        Route::get('locale/{locale}', LocaleController::class)->name('switch');
    });

    Route::prefix('s/{token}')->name('shares.')->group(function (): void {
        Route::get('/', [RecordShareController::class, 'show'])
            ->middleware('throttle:30,1')
            ->name('show');
        Route::post('acknowledge', [RecordShareController::class, 'acknowledge'])
            ->middleware('throttle:10,1')
            ->name('acknowledge');
        Route::post('dispute', [RecordShareController::class, 'dispute'])
            ->middleware('throttle:10,1')
            ->name('dispute');
        Route::post('verification/request', [RecordShareController::class, 'requestVerification'])
            ->middleware('throttle:3,1')
            ->name('verification.request');
        Route::post('verification/verify', [RecordShareController::class, 'verifyVerification'])
            ->middleware('throttle:10,1')
            ->name('verification.verify');
        Route::post('proposals/{proposal}/respond', [RecordShareController::class, 'respondProposal'])
            ->middleware('throttle:10,1')
            ->name('proposals.respond');
        Route::post('proposals/{proposal}/counter', [RecordShareController::class, 'counterProposal'])
            ->middleware('throttle:10,1')
            ->name('proposals.counter');
        Route::post('payments/report', [RecordShareController::class, 'reportPayment'])
            ->middleware('throttle:10,1')
            ->name('payments.report');
        Route::post('link-account', [RecordShareController::class, 'linkAccount'])
            ->middleware(['auth', 'throttle:10,1'])
            ->name('link-account');
        Route::post('unlink-account', [RecordShareController::class, 'unlinkAccount'])
            ->middleware(['auth', 'throttle:10,1'])
            ->name('unlink-account');
        Route::get('evidence/{attachment}', [RecordShareController::class, 'evidence'])
            ->middleware('throttle:30,1')
            ->name('evidence.download');
    });

    Route::prefix('legacy')->name('legacy.')->group(function (): void {
        Route::get('contacts/{contact}/request', [LegacyHandoverController::class, 'requestForm'])
            ->middleware('throttle:30,1')
            ->name('request.form');
        Route::post('contacts/{contact}/request', [LegacyHandoverController::class, 'submitRequest'])
            ->middleware('throttle:3,1')
            ->name('request.submit');
        Route::get('requests/{request}', [LegacyHandoverController::class, 'status'])
            ->middleware('throttle:30,1')
            ->name('status');
        Route::post('requests/{request}/verify', [LegacyHandoverController::class, 'verify'])
            ->middleware('throttle:10,1')
            ->name('verify');
        Route::get('handover/{request}', [LegacyHandoverController::class, 'handover'])
            ->middleware('throttle:30,1')
            ->name('handover');
        Route::get('handover/{request}/evidence/{attachment}', [LegacyHandoverController::class, 'evidence'])
            ->middleware('throttle:30,1')
            ->name('evidence.download');
    });

    Route::middleware(['auth', 'verified'])->group(function (): void {
        Route::post('legacy/handover-package', [HandoverPackageController::class, 'download'])
            ->middleware(['password.confirm', 'throttle:5,1'])
            ->name('legacy.package.download');
        Route::post('legacy/handover-package/preview', [HandoverPackageController::class, 'preview'])
            ->middleware(['password.confirm', 'throttle:10,1'])
            ->name('legacy.package.preview');
        Route::get('settings/workspaces', ProfileMemberships::class)->name('workspaces.index');
        Route::prefix('settings/private-recovery')->name('private-recovery.')->middleware('password.confirm')->group(function (): void {
            Route::get('/', [ProfileExportController::class, 'recoveryIndex'])->name('index');
            Route::get('{membership}', [ProfileExportController::class, 'recover'])->middleware('throttle:5,1')->name('download');
            Route::post('{membership}/transfer', [ProfileExportController::class, 'transfer'])->middleware('throttle:5,1')->name('transfer');
        });
        Route::get('settings/private-statements/export', PrivateImportsExportController::class)->middleware(['password.confirm', 'throttle:5,1'])->name('private-statements.export');
        Route::prefix('settings/private-notes')->name('private-notes.')->middleware('password.confirm')->group(function (): void {
            Route::get('/', [PrivateNotesController::class, 'index'])->name('index');
            Route::get('export', PrivateNotesExportController::class)->middleware('throttle:5,1')->name('export');
            Route::patch('{note}', [PrivateNotesController::class, 'update'])->middleware('throttle:20,1')->name('update');
        });
        Route::name('notifications.')->group(function (): void {
            Route::get('notifications', NotificationCenter::class)->name('index');
        });
        Route::name('help.')->group(function (): void {
            Route::get('help/promise-support', static function (): View {
                $user = auth()->user();
                $showMalaysiaAssistance = $user instanceof User && $user->financialProfiles()->where('country_code', 'MY')->exists();

                return view('help.promise-support', ['showMalaysiaAssistance' => $showMalaysiaAssistance]);
            })->name('promise-support');
        });
        Route::name('today.')->group(function (): void {
            Route::get('p/{profile}/today', TodayIndex::class)->name('index');
        });
        Route::prefix('p/{profile}/promises')->name('promises.')->group(function (): void {
            Route::get('/', PromisesIndex::class)->name('index');
            Route::get('create', CreatePromise::class)->name('create');
            Route::get('{record}', ShowPromise::class)->scopeBindings()->name('show');
        });
        Route::prefix('p/{profile}/people')->name('people.')->group(function (): void {
            Route::get('/', PeopleIndex::class)->name('index');
            Route::get('{party}', PartyShow::class)->scopeBindings()->name('show');
            Route::get('{party}/statement', PartyStatementController::class)->scopeBindings()->middleware('throttle:10,1')->name('statement');
            Route::get('{party}/statement.pdf', [PartyStatementController::class, 'pdf'])->scopeBindings()->middleware('throttle:10,1')->name('statement.pdf');
        });
        Route::name('members.')->group(function (): void {
            Route::get('p/{profile}/settings/members', MembersIndex::class)->name('index');
        });
        Route::name('profile-settings.')->group(function (): void {
            Route::get('p/{profile}/settings', ProfileSettings::class)->name('edit');
        });
        Route::name('profile-tokens.')->group(function (): void {
            Route::get('p/{profile}/settings/tokens', ProfileTokens::class)->name('index');
        });
        Route::prefix('p/{profile}/exports')->name('profile.exports.')->group(function (): void {
            Route::get('promises.csv', [ProfileExportController::class, 'csv'])->name('csv');
            Route::get('promises.json', [ProfileExportController::class, 'json'])->name('json');
            Route::get('promises.zip', [ProfileExportController::class, 'zip'])->name('zip');
            Route::get('{format}/{export}', [ProfileExportController::class, 'download'])
                ->whereIn('format', ['csv', 'json'])
                ->middleware('signed')
                ->name('download');
        });
        Route::name('imports.')->group(function (): void {
            Route::get('p/{profile}/imports', ImportsIndex::class)->name('index');
            Route::post('p/{profile}/capture-offline', [CaptureStoreController::class, 'store'])
                ->middleware('throttle:30,1')
                ->name('capture.offline.store');
            Route::get('p/{profile}/imports/{row}/original', [CaptureStoreController::class, 'original'])
                ->middleware('throttle:30,1')
                ->name('capture.original');
        });
        Route::name('exchange-rates.')->group(function (): void {
            Route::get('p/{profile}/exchange-rates', ExchangeRatesIndex::class)->name('index');
        });
        Route::prefix('p/{profile}/plans')->name('plans.')->group(function (): void {
            Route::get('/', PlansIndex::class)->name('index');
            Route::get('{budgetPeriod}', PlansShow::class)->scopeBindings()->name('show');
        });
        Route::name('attachments.')->group(function (): void {
            Route::get('p/{profile}/attachments/{attachment}/download', [AttachmentController::class, 'download'])
                ->scopeBindings()
                ->middleware('signed')
                ->name('download');
        });
    });

    Route::middleware(['auth', 'verified'])->name('invitations.')->group(function (): void {
        Route::get('invitations/{token}', [AcceptInvitationController::class, 'show'])->middleware('throttle:30,1')->name('show');
        Route::post('invitations/{token}', [AcceptInvitationController::class, 'accept'])->middleware('throttle:10,1')->name('accept');
    });

    Route::middleware(['auth'])->name('profile.')->group(function (): void {
        Route::livewire('settings/profile', 'pages::settings.profile')->name('edit');
    });

    Route::middleware(['auth', 'verified'])->group(function (): void {
        Route::name('appearance.')->group(function (): void {
            Route::livewire('settings/appearance', 'pages::settings.appearance')->name('edit');
        });

        Route::name('security.')->group(function (): void {
            Route::livewire('settings/security', 'pages::settings.security')
                ->middleware(['password.confirm'])
                ->name('edit');
        });
    });

    Route::name('well-known.')->group(function (): void {
        Route::get('.well-known/passkey-endpoints', fn () => response()->json([
            'enroll' => route('security.edit'),
            'manage' => route('security.edit'),
        ]))->name('passkeys');
    });
});

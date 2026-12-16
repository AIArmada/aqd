<?php

declare(strict_types=1);

namespace App\Features\Aqd;

use App\Features\Aqd\Commands\DisposeDetachedEvidence;
use App\Features\Aqd\Commands\ExpireProfileExports;
use App\Features\Aqd\Commands\ExpireSupportAccessGrants;
use App\Features\Aqd\Commands\GenerateDueCharges;
use App\Features\Aqd\Commands\GenerateDueOccurrences;
use App\Features\Aqd\Commands\ReconcileEvidenceUploads;
use App\Features\Aqd\Commands\ResumeDuePauses;
use App\Features\Aqd\Commands\SendDueReminders;
use App\Features\Aqd\Commands\SetProfileEntitlement;
use App\Features\Aqd\Domain\Attachments\EvidenceScanner;
use App\Features\Aqd\Domain\Billing\BillingProvider;
use App\Features\Aqd\Domain\Billing\HmacBillingProvider;
use App\Features\Aqd\Domain\Money\MoneyRangeException;
use App\Features\Aqd\Domain\Queries\NotificationVisibilityQuery;
use App\Features\Aqd\Domain\Queries\OutstandingBalance;
use App\Features\Aqd\EntryPoints\Auth\FortifyServiceProvider;
use App\Features\Aqd\EntryPoints\Filament\AdminPanelProvider;
use App\Features\Aqd\Listeners\CreatePersonalProfileForUser;
use App\Features\Aqd\Models\AccountDeletionReview;
use App\Features\Aqd\Models\Attachment;
use App\Features\Aqd\Models\FinancialProfile;
use App\Features\Aqd\Models\Obligation;
use App\Features\Aqd\Models\Party;
use App\Features\Aqd\Models\Passkey;
use App\Features\Aqd\Models\Record;
use App\Features\Aqd\Models\SupportAccessGrant;
use App\Features\Aqd\Models\SupportAuditEntry;
use App\Features\Aqd\Models\SupportCase;
use App\Features\Aqd\Models\User;
use App\Features\Aqd\Persistence\ClamAvEvidenceScanner;
use App\Features\Aqd\Persistence\SupportAuditLogger;
use App\Features\Aqd\Policies\AccountDeletionReviewPolicy;
use App\Features\Aqd\Policies\AttachmentPolicy;
use App\Features\Aqd\Policies\FinancialProfilePolicy;
use App\Features\Aqd\Policies\ObligationPolicy;
use App\Features\Aqd\Policies\PartyPolicy;
use App\Features\Aqd\Policies\RecordPolicy;
use App\Features\Aqd\Policies\SupportAccessGrantPolicy;
use App\Features\Aqd\Policies\SupportAuditEntryPolicy;
use App\Features\Aqd\Policies\SupportCasePolicy;
use App\Features\Aqd\Policies\UserPolicy;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Passkeys\Passkeys;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config(['auth.providers.users.model' => User::class]);
        Passkeys::useUserModel(User::class);
        Passkeys::usePasskeyModel(Passkey::class);

        $this->app->bind(BillingProvider::class, HmacBillingProvider::class);
        $this->app->bind(EvidenceScanner::class, ClamAvEvidenceScanner::class);
        $this->app->scoped(OutstandingBalance::class);
        $this->app->scoped(SupportAuditLogger::class);
        $this->app->register(FortifyServiceProvider::class);
        $this->app->register(AdminPanelProvider::class);

        $this->callAfterResolving(Handler::class, static function (Handler $handler): void {
            $handler->map(MoneyRangeException::class, static fn (MoneyRangeException $exception): HttpException => new HttpException(422, __('records.money_range_exceeded'), $exception));
        });

        Factory::guessFactoryNamesUsing(static function (string $modelName): string {
            /** @var class-string<Factory<Model>> $factory */
            $factory = 'Database\\Factories\\'.class_basename($modelName).'Factory';

            return $factory;
        });
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Routes/web.php');
        $this->loadRoutesFrom(__DIR__.'/Routes/api.php');

        if ($this->app->runningInConsole()) {
            require __DIR__.'/Routes/console.php';
        }

        $this->commands([
            DisposeDetachedEvidence::class,
            ExpireProfileExports::class,
            ExpireSupportAccessGrants::class,
            GenerateDueCharges::class,
            GenerateDueOccurrences::class,
            ReconcileEvidenceUploads::class,
            ResumeDuePauses::class,
            SendDueReminders::class,
            SetProfileEntitlement::class,
        ]);

        Livewire::addPersistentMiddleware([RequirePassword::class]);
        Livewire::addLocation(classNamespace: 'App\Features\Aqd\EntryPoints\Livewire');

        Gate::policy(AccountDeletionReview::class, AccountDeletionReviewPolicy::class);
        Gate::policy(FinancialProfile::class, FinancialProfilePolicy::class);
        Gate::policy(Attachment::class, AttachmentPolicy::class);
        Gate::policy(Obligation::class, ObligationPolicy::class);
        Gate::policy(Party::class, PartyPolicy::class);
        Gate::policy(Record::class, RecordPolicy::class);
        Gate::policy(SupportAccessGrant::class, SupportAccessGrantPolicy::class);
        Gate::policy(SupportAuditEntry::class, SupportAuditEntryPolicy::class);
        Gate::policy(SupportCase::class, SupportCasePolicy::class);
        Gate::policy(User::class, UserPolicy::class);

        Event::listen('eloquent.created: '.User::class, CreatePersonalProfileForUser::class);

        View::composer('*::app.sidebar', function (ViewContract $view): void {
            $user = Auth::user();
            $view->with('unreadNotificationCount', $user instanceof User ? app(NotificationVisibilityQuery::class)->forUser($user)->whereNull('read_at')->count() : 0);
        });
    }
}

<?php

namespace App\Providers;

use App\Actions\Fortify\DisableTwoFactorAuthenticationUnlessRequired;
use App\Enums\Locale;
use App\Http\Middleware\EnsureTwoFactorIsEnabled;
use App\Models\Account;
use App\Models\Activity;
use App\Models\AnnualPlan;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\DonorReport;
use App\Models\HrDepartment;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalStatusNote;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateFiller;
use App\Models\Result;
use App\Models\Risk;
use App\Models\RiskLibrary;
use App\Models\Role;
use App\Models\StrategicPillar;
use App\Models\Strategy;
use App\Models\Supervision;
use App\Models\Task;
use App\Models\TransfersTracking;
use App\Models\User;
use App\Notifications\Alerts\NotificationSettings;
use App\Support\ApprovalFollowUp;
use App\Support\Desk\Destinations;
use App\Support\Desk\PageCards;
use App\Support\Desk\Panels;
use App\Support\Desk\Shortcuts;
use App\Support\MonthlyReportPreparers;
use App\Support\Reporting\ActiveReports;
use App\Support\RouteSlugs;
use App\Support\SupervisionMap;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\DevCommands;
use Illuminate\Foundation\Events\LocaleUpdated;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Livewire\Component;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->disableDebugInProduction();

        // One instance per request or job, so queue workers never hold stale values.
        $this->app->scoped(NotificationSettings::class);
        $this->app->scoped(RouteSlugs::class);
        $this->app->scoped(ApprovalFollowUp::class);
        $this->app->scoped(SupervisionMap::class);
        $this->app->scoped(MonthlyReportPreparers::class);
        // The Desk's catalogues are asked many times per page (sidebar, Ask, cards, tabs, drops): built once per request.
        $this->app->scoped(Destinations::class);
        $this->app->scoped(Panels::class);
        $this->app->scoped(Shortcuts::class);
        $this->app->scoped(PageCards::class);

        $this->registerDevCommands();

        $this->configureFortifyActions();
    }

    /**
     * Debug error pages show code, SQL with its bindings, file paths and
     * request data, so production never renders them, even when
     * APP_DEBUG=true slips into the live .env. This runs in register(), before
     * any provider boots, so an error thrown during boot is covered too.
     *
     * The misconfiguration is logged once a day rather than on every request;
     * a cache failure falls back to logging, never to breaking the request.
     */
    protected function disableDebugInProduction(): void
    {
        if (! $this->app->isProduction() || ! config('app.debug')) {
            return;
        }

        config(['app.debug' => false]);

        $this->app->booted(function (): void {
            if (rescue(fn (): bool => Cache::add('security.debug-forced-off', true, now()->addDay()), true, report: false)) {
                Log::critical('APP_DEBUG=true is set in production; debug mode was forced off. Set APP_DEBUG=false in the live .env.');
            }
        });
    }

    /**
     * Production is served over HTTPS only (see RedirectToHttps), so every
     * URL it generates is https: pages, assets, the Livewire endpoints and the
     * links in emails sent from queued jobs, even when APP_URL was copied from
     * a local http:// .env. That misconfiguration is logged once a day, like
     * APP_DEBUG above; a cache failure falls back to logging.
     */
    protected function configureHttps(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        URL::forceHttps();

        if (str_starts_with((string) config('app.url'), 'https://')) {
            return;
        }

        if (rescue(fn (): bool => Cache::add('security.app-url-not-https', true, now()->addDay()), true, report: false)) {
            Log::critical('APP_URL does not start with https:// in production; generated links were forced to https. Set APP_URL=https://... in the live .env.');
        }
    }

    /**
     * `php artisan dev` also runs the scheduler, so notification alerts,
     * digests and snooze wake-ups fire locally exactly as they will in
     * production (where cron runs schedule:run every minute).
     */
    protected function registerDevCommands(): void
    {
        DevCommands::artisan('schedule:work', 'scheduler');
        DevCommands::artisan('queue:listen ai --queue=ai --tries=1 --timeout=0', 'ai-queue');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configurePretendToday();
        $this->configureHttps();
        $this->configureMorphMap();
        $this->configureLivewire();
        $this->configureRateLimiting();
        $this->configureDateLocale();
        $this->configureApprovalFollowUp();
        $this->forgetActiveReportsOnChange();
    }

    /**
     * Work a donor approval already decided may be finished later by the
     * user running it (ApprovalFollowUp); outside that, policies decide.
     */
    protected function configureApprovalFollowUp(): void
    {
        Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $this->app->make(ApprovalFollowUp::class)->grants($user, $ability, $arguments));
    }

    /**
     * The Report Tracker keeps each viewer's rows for a few minutes
     * (ActiveReports); a change to any record they are read from forgets them,
     * and so does a change of who prepares, validates or follows them: MEAL
     * coverage, template fillers, supervision, a program's manager, and the
     * MEAL Manager slot or a role or permission change (pivots and settings
     * fire no model events, so their recorded activity is the signal).
     */
    protected function forgetActiveReportsOnChange(): void
    {
        $models = [
            MonthlyReport::class,
            DonorReport::class,
            ReportTemplate::class,
            ProposalLocation::class,
            Proposal::class,
            DonorProposal::class,
            Donor::class,
            MealCoverageAssignment::class,
            ReportTemplateFiller::class,
            Supervision::class,
            Program::class,
        ];

        foreach ($models as $model) {
            $model::saved(fn () => ActiveReports::forget());
            $model::deleted(fn () => ActiveReports::forget());
        }

        Activity::created(function (Activity $activity): void {
            if (in_array($activity->event, ['user.role_changed', 'user.permissions_changed', 'role.permissions_changed', 'notification_settings.meal_manager_changed'], true)) {
                ActiveReports::forget();
            }
        });
    }

    /**
     * Keep the Syrian month names whenever the app locale changes, not only
     * when SetLocale runs: Livewire re-applies the locale while it renders
     * components, and Carbon's own LocaleUpdated listener then resets dates
     * to plain "ar" (نوفمبر instead of تشرين الثاني). This listener is
     * registered after Carbon's, so it has the last word.
     */
    protected function configureDateLocale(): void
    {
        Event::listen(LocaleUpdated::class, function (LocaleUpdated $event): void {
            $carbonLocale = (Locale::tryFrom($event->locale) ?? Locale::English)->carbonLocale();

            Carbon::setLocale($carbonLocale);
            CarbonImmutable::setLocale($carbonLocale);
        });
    }

    /**
     * Livewire re-runs only its own list of route middleware (auth and
     * authorization) on update requests. The two-factor requirement joins it,
     * so a component rendered on a page that requires two-factor cannot be
     * driven by someone who still has to turn it on. Components rendered on
     * the security page itself (the layout's notification bell, say) carry
     * that page's route instead, so every hydrated component outside the
     * enrolment set is checked as well.
     */
    protected function configureLivewire(): void
    {
        Livewire::addPersistentMiddleware([EnsureTwoFactorIsEnabled::class]);

        Livewire::listen('hydrate', function (mixed $component): void {
            if ($component instanceof Component) {
                EnsureTwoFactorIsEnabled::guardLivewireComponent($component);
            }
        });

        // Every wire:click/wire:model/etc in the app posts to this single
        // endpoint, so it's the highest-value target for a volumetric
        // (resource-exhaustion) attack. Persistent middleware only re-applies
        // middleware already present on the page route being driven, so it
        // can't rate limit the endpoint itself; the update route has to be
        // throttled directly instead. $path keeps Livewire's obfuscated,
        // per-install endpoint path rather than hardcoding it.
        Livewire::setUpdateRoute(fn ($handle, $path) => Route::post($path, $handle)
            ->middleware(['throttle:livewire']));

        $this->prefetchNavigateLinksOnHover();
    }

    /**
     * Every `wire:navigate` link in a Blade view compiles as
     * `wire:navigate.hover`: Livewire starts fetching the page once the
     * pointer rests on the link (or it takes focus) for 60 ms, so the page
     * is usually there by the time the click lands (user decision
     * 2026-11-10, "every click like thunder"). Done once here instead of
     * in hundreds of views; a link that already names a modifier is left
     * alone. On My desk, desk-tabs.js stops Livewire's hover fetch for
     * links that open as Desk tabs and warms the tab's frame instead.
     */
    protected function prefetchNavigateLinksOnHover(): void
    {
        Blade::precompiler(fn (string $template): string => preg_replace('/(\swire:navigate)(?![\w.:-])/', '$1.hover', $template) ?? $template);
    }

    /**
     * Fortify's own "disable two-factor" endpoint cannot switch it off for a
     * role that requires it; half-finished set-ups are still cleared.
     */
    protected function configureFortifyActions(): void
    {
        $this->app->bind(DisableTwoFactorAuthentication::class, DisableTwoFactorAuthenticationUnlessRequired::class);
    }

    /**
     * Rate limiters shared across the app (outside Fortify's own auth
     * limiters, which live in FortifyServiceProvider).
     *
     * Keyed by user id where available, falling back to IP for guests, so an
     * office sharing one IP never throttles each other the way a plain
     * per-IP limit would.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('livewire', fn (Request $request) => Limit::perMinute(180)->by(
            (string) ($request->user()->id ?? $request->ip()),
        ));

        // On the whole `web` group (see bootstrap/app.php): the login page
        // and the other pages a signed-out visitor can reach had no limit,
        // so one machine could request them without end. Signed-in people
        // are not counted here; an office behind one IP stays far below 300
        // signed-out requests a minute.
        RateLimiter::for('guest', fn (Request $request) => $request->user() === null
            ? Limit::perMinute(300)->by('guest:'.$request->ip())
            : Limit::none());

        // File download/preview routes had no limiter at all: a signed-in
        // user (or a hijacked session) could otherwise script sequential
        // requests to exfiltrate every attachment in the system.
        RateLimiter::for('files', fn (Request $request) => Limit::perMinute(60)->by(
            (string) ($request->user()->id ?? $request->ip()),
        ));

        RateLimiter::for('locale', fn (Request $request) => Limit::perMinute(10)->by(
            (string) ($request->user()->id ?? $request->ip()),
        ));

        // POST /desk/items: "Add to desk" from a page, a Desk tab or the Ask
        // bar. Someone arranging their Desk adds a few things in a row, so it
        // allows more than the locale switch while still stopping a script.
        RateLimiter::for('desk', fn (Request $request) => Limit::perMinute(60)->by(
            (string) ($request->user()->id ?? $request->ip()),
        ));

        // POST /broadcasting/auth: a page authorizes its one private channel
        // once per load (and on a reconnect), so 30 a minute is far above
        // real use while stopping a script from hammering it.
        RateLimiter::for('broadcasting', fn (Request $request) => Limit::perMinute(30)->by(
            (string) ($request->user()->id ?? $request->ip()),
        ));

        // The resend endpoint used a flat, IP-only throttle: a distributed
        // caller could spam resends for one still-authenticating login from
        // many IPs. Stacked with a per-IP limit so a single IP can't spam
        // resends across many guest sessions either.
        RateLimiter::for('email-two-factor-resend', fn (Request $request) => [
            Limit::perMinute(2)->by('minute:'.$request->session()->get('login.id')),
            Limit::perHour(10)->by('hour:'.$request->session()->get('login.id')),
            Limit::perMinute(5)->by($request->ip()),
        ]);
    }

    /**
     * Map every polymorphic type this application stores.
     *
     * Every morph column — `plan_indicators.source_type`, `media.mediable_type`
     * and `tasks.source_type` — is VARCHAR(50), so short keys are stored rather
     * than fully qualified class names.
     *
     * enforceMorphMap() is global: any model on either side of ANY morph must
     * appear here or getMorphClass() throws ClassMorphViolationException.
     * `annual_plan` and `proposal` are the sources a target can be committed
     * in; `proposal`, `proposal_location`, `proposal_status_note` and
     * `donor_report` are owners a file can be attached to; `proposal`,
     * `proposal_location`, `program` and `department` are the sources a task
     * can be raised against; `user` is the model side of
     * spatie/laravel-permission's `model_has_roles`/`model_has_permissions`
     * polymorphic pivots and the notifiable side of the inbox; `role` is the
     * subject of role and permission changes in the audit trail. Every model
     * activity is recorded against (see App\Notifications\TracksActivity) is
     * mapped too, because `activities.subject_type` and
     * `notifications.subject_type` store these keys.
     */
    protected function configureMorphMap(): void
    {
        Relation::enforceMorphMap([
            'annual_plan' => AnnualPlan::class,
            'proposal' => Proposal::class,
            'proposal_status_note' => ProposalStatusNote::class,
            'program' => Program::class,
            'department' => HrDepartment::class,
            'user' => User::class,
            'task' => Task::class,
            'strategy' => Strategy::class,
            'risk' => Risk::class,
            'risk_library' => RiskLibrary::class,
            'indicator' => Indicator::class,
            'plan_indicator' => PlanIndicator::class,
            'result' => Result::class,
            'report' => Report::class,
            'donor' => Donor::class,
            'donor_proposal' => DonorProposal::class,
            'donor_report' => DonorReport::class,
            'transfer' => TransfersTracking::class,
            'account' => Account::class,
            'role' => Role::class,
            'library_indicator' => LibraryIndicator::class,
            'strategic_pillar' => StrategicPillar::class,
            'meal_coverage' => MealCoverageAssignment::class,
            'supervision' => Supervision::class,
            'monthly_report' => MonthlyReport::class,
            'report_template' => ReportTemplate::class,
            'proposal_location' => ProposalLocation::class,
        ]);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        // Turns three silent classes of bug into loud failures outside
        // production: lazy loading (N+1), mass assignment that quietly discards
        // attributes, and reading an attribute that was never retrieved.
        Model::shouldBeStrict(! app()->isProduction());

        Date::use(CarbonImmutable::class);

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Outside production, APP_PRETEND_TODAY (Y-m-d) moves "today" for the
     * whole app, keeping the clock time, so month-based flows (annual plan
     * monthly updates) can be tried before their month comes. Off when empty.
     */
    private function configurePretendToday(): void
    {
        $pretend = config('app.pretend_today');

        if ($this->app->isProduction() || $this->app->runningUnitTests() || ! is_string($pretend) || $pretend === '') {
            return;
        }

        $now = CarbonImmutable::parse($pretend)->setTimeFrom(CarbonImmutable::now());
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        // File sessions expire by the file's real modified time, which the moved clock reads as months old:
        // every login was dropped (419). Database sessions stamp last_activity with the same moved clock.
        if (config('session.driver') === 'file') {
            config(['session.driver' => 'database']);
        }

        // Livewire deletes temporary uploads older than 24 hours by the file's real time: with the clock
        // moved, a file uploaded a second ago looked months old and was deleted before it was saved.
        config(['livewire.temporary_file_upload.cleanup' => false]);

        $this->keepPretendTodayCacheApart($now->toDateString());
    }

    /**
     * Gives each pretend date its own file-cache folder.
     *
     * Cache entries carry an expiry stamped by the moved clock. Left in the
     * shared folder they outlive the real clock by months once the pretend
     * date is cleared: the Livewire rate-limit counter never reset, reached
     * its cap, and every Livewire request was refused with a 429 (2026-11-13).
     */
    protected function keepPretendTodayCacheApart(string $pretendDate): void
    {
        config(['cache.stores.file.path' => storage_path('framework/cache/pretend-'.$pretendDate)]);
    }
}

<?php

namespace App\Providers;

use App\Activity\ActivityRecorder;
use App\Activity\LastActivity;
use App\Auth\PasswordStepUp;
use App\Auth\StepUp;
use App\Billing\BillingSettings;
use App\Billing\Card\CardSettings;
use App\Billing\Card\LiveStripeGateway;
use App\Billing\Card\StripeGateway;
use App\Billing\Card\UnconfiguredStripeGateway;
use App\Billing\Store\GooglePlayBilling;
use App\Billing\Store\StoreBilling;
use App\Billing\Store\UnconfiguredStoreBilling;
use App\Domain\LateFees\LateFeePolicy;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\FeatureCatalogue;
use App\Entitlements\UsageMeters;
use App\Listeners\AuditAuthEvents;
use App\Mail\MailSettings;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\DayClose;
use App\Models\Investor;
use App\Models\PersonalAccessToken;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use App\Notifications\Alerts\DailyDigest;
use App\Notifications\Push\FcmPushSender;
use App\Notifications\Push\LogPushSender;
use App\Notifications\Push\PushSender;
use App\Notifications\Push\PushSettings;
use App\Settings\SettingDefinition;
use App\Settings\SettingsRegistry;
use App\Sms\NoSmsProvider;
use App\Sms\SmsSender;
use App\Support\AppFirstTranslationLoader;
use App\Support\DatabaseFilesystem;
use App\Support\Dates;
use App\Support\FieldNames;
use App\Support\RequestMemo;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantScope;
use App\Theme\Appearance;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Pagination\Paginator;
use Illuminate\Routing\Events\Routing;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;
use Laravel\Passkeys\Passkeys;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\Sanctum;
use League\Flysystem\Filesystem;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend('translation.loader', fn ($loader, $app) => AppFirstTranslationLoader::from($loader, lang_path('app')));

        // Scoped: a fresh, empty tenant context for every request and every queued job.
        $this->app->scoped(CurrentTenant::class);

        // Answers a request asks for many times (the plan, a role), read once per request; every write is shown to it
        // so a change is seen at once (see boot).
        $this->app->scoped(RequestMemo::class);

        // E-mail goes through the SMTP server saved in /admin/mail (Sprint 3, D1), read only when a mail is about to go.
        // Before the tables exist (installing, migrating) there is nothing to read, and the defaults stay.
        // Laravel calls this on every lookup of the mailer, so it acts only before the first one builds it.
        $this->app->beforeResolving('mail.manager', function (): void {
            if ($this->app->resolved('mail.manager')) {
                return;
            }

            try {
                app(MailSettings::class)->apply();
            } catch (Throwable) {
                // No database yet: the configured mailer stays as it is.
            }
        });

        // A registry of closures set up once at boot (each module registers its own meter); safe to share.
        $this->app->singleton(UsageMeters::class);

        // The settings features declare for the workspace owner (see App\Settings). One per application instance.
        $this->app->singleton(SettingsRegistry::class);

        // How the workspace shows dates, read once per request or job (Win Plan CT26).
        $this->app->scoped(Dates::class);

        // Firebase once the owner has given its key (Win Plan PP9), in /admin/notifications or the environment; until then
        // pushes are only written to the log.
        $this->app->bind(PushSender::class, function ($app): PushSender {
            $account = $app->make(PushSettings::class)->account();

            return $account !== null ? new FcmPushSender($account) : new LogPushSender;
        });

        // Text messages wait for a provider (Sprint 3, D6): until one is chosen they are not offered anywhere.
        $this->app->bind(SmsSender::class, NoSmsProvider::class);

        // The store that sells subscriptions in the app (Win Plan PP13): Google Play once the super admin has saved its
        // package and service account in /admin/billing, and until then a store that decides nothing.
        $this->app->bind(StoreBilling::class, function ($app): StoreBilling {
            $settings = $app->make(BillingSettings::class);
            $package = $settings->playPackage();
            $account = $settings->playAccount();

            return $package !== null && $account !== null ? new GooglePlayBilling($package, $account) : new UnconfiguredStoreBilling;
        });

        // Pro by card (spec 2026-10-27): Stripe once a secret key is saved in /admin/billing (or set in the
        // environment), and until then a gateway that sends nothing anywhere.
        $this->app->bind(StripeGateway::class, function ($app): StripeGateway {
            $settings = $app->make(CardSettings::class);

            return $settings->secretKey() !== null ? new LiveStripeGateway($settings) : new UnconfiguredStripeGateway;
        });

        // One per request: the live look is read once however many parts of a page ask for it.
        $this->app->scoped(Appearance::class);

        // What the admin's tools know about each feature. The enum answers; in the local environment a developer may
        // unlock some core switches to try the cockpit (QISTAS_PREVIEW_UNLOCK), and nowhere else.
        $this->app->singleton(FeatureCatalogue::class, function ($app): FeatureCatalogue {
            $unlocked = $app->environment('local')
                ? array_filter(array_map('trim', explode(',', (string) config('qistas.preview_unlock'))))
                : [];

            return $unlocked === []
                ? new FeatureCatalogue
                : new FeatureCatalogue(locked: fn (Feature $feature): bool => $feature->isCore() && ! in_array($feature->value, $unlocked, true));
        });

        // The ways a signed-in person proves it is still them before something serious (App\Auth\StepUp). Every way is
        // a class in this tag; the phone code and the other-service methods add themselves here. Bound, not shared, and
        // built from the tag each time, so a method tagged later is seen by the next one that asks.
        $this->app->tag([PasswordStepUp::class], 'step-up.methods');
        $this->app->bind(StepUp::class, fn ($app): StepUp => new StepUp($app->tagged('step-up.methods')));

        // The passkey package registers sign-in endpoints on its own. They stay off until their UI ships.
        Passkeys::ignoreRoutes();

        // The breached-password lookup fails open when the service is down, but by default it waits 30 s
        // for it. Three seconds keeps sign-up responsive.
        $this->app->extend(
            UncompromisedVerifier::class,
            fn ($verifier, $app) => new NotPwnedVerifier($app->make(HttpFactory::class), 3),
        );
    }

    public function boot(): void
    {
        // Our own sentences live in lang/app/*.json, apart from the package-managed framework translations, and
        // win where both have one (see AppFirstTranslationLoader).

        // The private `files` disk kept in the database (Win Plan D5), on a host whose own disk does not last. Its
        // links are our own signed route, so they expire like a bucket's.
        Storage::extend('database', function (Application $app, array $config): FilesystemAdapter {
            $adapter = new DatabaseFilesystem($config['table'] ?? 'file_blobs', $config['connection'] ?? null);
            $disk = new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
            $disk->buildTemporaryUrlsUsing(fn (string $path, \DateTimeInterface $expires): string => URL::temporarySignedRoute('files.blob', $expires, ['path' => $path]));

            return $disk;
        });

        // Any write forgets what a request remembered about that table (a plan, a switch, a role), and every request
        // starts with nothing remembered, even where one process serves several.
        Event::listen(QueryExecuted::class, function (QueryExecuted $query): void {
            if ($this->app->resolved(RequestMemo::class)) {
                $this->app->make(RequestMemo::class)->written($query);
            }
        });
        Event::listen(Routing::class, function (): void {
            if ($this->app->resolved(RequestMemo::class)) {
                $this->app->make(RequestMemo::class)->forgetAll();
            }
        });

        Paginator::defaultView('pagination.qistas');
        Paginator::defaultSimpleView('pagination.qistas');

        // A bearer token whose id no row can have is nobody, never a query PostgreSQL refuses (see the model).
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // A mistake names the field the way its form labels it, in the person's language ("the price", never
        // "principal"). A validator that names its own fields keeps its names.
        ValidatorFacade::resolver(fn ($translator, array $data, array $rules, array $messages, array $attributes) => new Validator(
            $translator, $data, $rules, $messages, $attributes + FieldNames::all(),
        ));

        // A mistyped or malicious attribute fails loudly in development and tests instead of vanishing.
        // In production unfillable attributes are still never written; they are just not reported as errors.
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // Behind Vercel or a load balancer the request arrives over plain HTTP from the proxy; trusting its
        // X-Forwarded-* headers is what lets the app know the visitor used https and what their address is.
        if (($proxies = config('qistas.trusted_proxies')) !== null) {
            TrustProxies::at($proxies);
        }

        // The single password policy for sign-up, reset and change. Breach lookups use k-anonymity (only the
        // first 5 characters of a SHA-1 hash leave the server) and are skipped in the test suite.
        Password::defaults(fn () => Password::min(10)->mixedCase()->numbers()->symbols()
            ->when(! $this->app->environment('testing'), fn (Password $rule) => $rule->uncompromised()));

        Event::subscribe(AuditAuthEvents::class);

        // The everyday work of a business, for its activity log (Win Plan PP10).
        ActivityRecorder::register();
        // Each customer's last activity, to sort the list by (Win Plan PP12).
        LastActivity::register();

        // The late limit the morning summary counts against (Win Plan PP9).
        app(SettingsRegistry::class)->register(new SettingDefinition(
            key: DailyDigest::LATE_LIMIT_SETTING,
            feature: Feature::DailyDigest,
            type: 'int',
            default: 30,
            rules: ['min:1', 'max:365'],
            label: fn () => __('Late limit, in days'),
            help: fn () => __('The morning summary counts the customers later than this.'),
        ));

        // The late-fee policy (Win Plan K4), copied into each contract when it is made.
        LateFeePolicy::register(app(SettingsRegistry::class));
        // How dates are shown: Gregorian alone, or with the Hijri date beside it or first (Win Plan CT26).
        Dates::register(app(SettingsRegistry::class));

        // When the evening reminder to close the day goes out, on the workspace's own clock (daily-habit wave A, H4).
        app(SettingsRegistry::class)->register(new SettingDefinition(
            key: DayClose::CLOSING_TIME_SETTING,
            feature: Feature::DayClose,
            type: 'select',
            default: DayClose::DEFAULT_CLOSING_TIME,
            rules: [],
            label: fn () => __('Closing time'),
            help: fn () => __('The time of day, by the business’s clock, when Qistas reminds the team to close the day.'),
            options: array_combine(DayClose::CLOSING_TIMES, DayClose::CLOSING_TIMES),
        ));

        // Reports reveal every investor's money (Win Plan K8): everyone in the workspace but collectors.
        // Bringing a file of customers in (Win Plan K9): owners and managers.
        Gate::define('import', fn (User $user): bool => $user->roleIn(app(CurrentTenant::class)->id() ?? '')?->canImport() ?? false);
        Gate::define('view-reports', fn (User $user): bool => $user->roleIn(app(CurrentTenant::class)->id() ?? '')?->seesInvestors() ?? false);

        // Only a super admin changes what the platform has on, off or in beta; an admin may look.
        Gate::define('manage-platform-features', fn (User $user): bool => $user->platform_role === 'super_admin');

        // The same for the look of the product (colours, pictures, welcome banners).
        Gate::define('manage-appearance', fn (User $user): bool => $user->platform_role === 'super_admin');

        // And for putting a business on another plan: it gives away, or takes back, what people pay for.
        Gate::define('manage-plans', fn (User $user): bool => $user->platform_role === 'super_admin');

        // Where each signed-in device was last seen from (Win Plan PP16); written only when it changes.
        Event::listen(TokenAuthenticated::class, function (TokenAuthenticated $event): void {
            $ip = request()->ip();
            if ($ip !== null && $event->token->getAttribute('last_used_ip') !== $ip) {
                $event->token->forceFill(['last_used_ip' => $ip])->save();
            }
        });

        // @feature('key') ... @endfeature: shown only when the feature is on for the current workspace (not plan-locked,
        // not switched off by the platform). Nothing is shown outside a workspace.
        Blade::if('feature', function (string $key): bool {
            $tenant = app(CurrentTenant::class)->get();
            $feature = Feature::tryFrom($key);

            return $tenant !== null && $feature !== null && Entitlements::for($tenant)->check($feature)->enabled();
        });

        // How each counted feature is measured. Every module that has a limit registers its meter here.
        $meters = $this->app->make(UsageMeters::class);
        $meters->register(Feature::Customers, fn (Tenant $tenant): int => Customer::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenant->id)->count());
        // API access tokens made on purpose (see TokenController); a person's own phone sign-ins are not counted.
        $meters->register(Feature::ApiTokens, fn (Tenant $tenant): int => DB::table('personal_access_tokens as tokens')
            ->join('tenant_users as members', 'members.user_id', '=', 'tokens.tokenable_id')
            ->where('members.tenant_id', $tenant->id)
            ->where('tokens.tokenable_type', (new User)->getMorphClass())
            ->where('tokens.abilities', 'like', '%"integration"%')
            ->count());
        // Only contracts still running count: settled and cancelled ones free their place.
        $meters->register(Feature::ActiveContracts, fn (Tenant $tenant): int => Contract::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenant->id)->where('status', 'active')->count());
        // People in the business, plus the invitations still waiting: a place is held as soon as a link is made.
        $meters->register(Feature::Members, fn (Tenant $tenant): int => DB::table('tenant_users')->where('tenant_id', $tenant->id)->count()
            + TenantInvitation::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->open()->count());
        // Investors who can still fund contracts, the business's own capital included (Free keeps that one only).
        // The import's limit is the rows one file may have: nothing accumulates, so nothing is ever used up.
        $meters->register(Feature::Import, fn (Tenant $tenant): int => 0);
        $meters->register(Feature::Investors, fn (Tenant $tenant): int => Investor::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenant->id)->whereNull('archived_at')->count());
    }
}

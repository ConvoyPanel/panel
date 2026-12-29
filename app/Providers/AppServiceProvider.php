<?php

namespace App\Providers;

use App\Auth\Socialite\OidcProvider;
use App\Enums\Api\ApiKeyType;
use App\Enums\Server\FailureCause;
use App\Http\QueryBuilderRequest;
use App\Models\Passkey;
use App\Models\PersonalAccessToken;
use App\Models\Server;
use App\Models\SessionRecord;
use App\Services\Anchor\PanelIdentity;
use App\Services\Auth\OAuthAuthenticationService;
use App\Services\Auth\OAuthConfigurator;
use App\Services\Mail\MailConfigurator;
use App\Services\Mail\MailLogoComposer;
use App\Services\Nodes\NodeChangePause;
use App\Services\Nodes\NodeReachability;
use App\Services\Servers\ConsoleCloser;
use App\Services\Servers\RecognizedGuests;
use App\Support\Api\DataAnswer;
use App\Support\Api\TokenRequest;
use App\Support\Api\UnknownFields;
use App\Support\Locales;
use App\Support\PseudoTranslator;
use App\Support\Validation\Validator;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidatorFactory;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Contracts\Factory as Socialite;
use Spatie\LaravelData\Resolvers\TransformedDataResolver;
use Spatie\QueryBuilder\QueryBuilderRequest as BaseQueryBuilderRequest;

class AppServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // What every QueryBuilder::for() reads its filters from.
        $this->app->bind(
            BaseQueryBuilderRequest::class,
            fn ($app) => QueryBuilderRequest::fromRequest($app['request']),
        );

        // How a Data object becomes an answer.
        $this->app->bind(TransformedDataResolver::class, DataAnswer::class);

        // Reads the key files once per request or job, and again after a
        // rotation changes them.
        $this->app->scoped(PanelIdentity::class);

        // Every client of one request or job has to share it.
        $this->app->scoped(NodeReachability::class);
        $this->app->scoped(RecognizedGuests::class);

        // Read from the database once per request or job.
        $this->app->scoped(NodeChangePause::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Drop a session's metadata row and close its consoles when it logs out. The Logout event fires before the session
        // is invalidated, so the id is still the one that was recorded. The event carries no request,
        // so read the session off the current one via the helper.
        Event::listen([Logout::class, CurrentDeviceLogout::class], function (): void {
            $session = session();

            if ($session->isStarted()) {
                SessionRecord::query()
                    ->where('session_id', $session->getId())
                    ->delete();

                app(ConsoleCloser::class)->forSession($session->getId());
            }
        });

        // Once something validates: earlier, it would hold a translator from before bootLocale().
        $this->callAfterResolving('validator', fn (ValidatorFactory $factory) => $factory->resolver(
            fn (mixed ...$arguments) => new Validator(...$arguments),
        ));

        $this->bootLocale();
        $this->bootRoute();
        $this->bootRateLimits();
        $this->bootStrictTokenRequests();
        $this->bootOidc();
        $this->bootMail();
        $this->bootOAuth();
    }

    /**
     * Commands and queued jobs run in English. What they say ends up in logs and in the database,
     * where everyone sees the same text and {@see FailureCause} looks for English phrases. Mail
     * they send is in the recipient's language all the same, through User::preferredLocale().
     */
    public function bootLocale(): void
    {
        $this->app->extend('translator', function (Translator $translator) {
            if (! config('app.debug')) {
                return $translator;
            }

            $pseudo = new PseudoTranslator($translator->getLoader(), $translator->getLocale());
            $pseudo->setFallback($translator->getFallback());

            return $pseudo;
        });

        if ($this->app->runningInConsole()) {
            $this->app->setLocale(Locales::SOURCE);
        }
    }

    /**
     * Let the panel's stored SMTP settings override MAIL_* before anything resolves a mailer.
     *
     * Hooked to the mail manager rather than run at boot, for two reasons. It is a database read,
     * and the overwhelming majority of requests never send anything — paying for it on every one
     * of them buys nothing. And resolving settings during boot pins them before anything else in
     * the process can have finished setting the database up, which is exactly how the first test
     * in a suite ended up holding values from before its own migrations ran.
     *
     * The manager reads `config('mail.mailers.*')` when a mailer is built, not when the manager
     * itself is constructed, so writing the config here lands in time.
     *
     * Deliberately swallowing everything: a panel that will not serve a request because it cannot
     * look up its own mail configuration would be a far worse failure than one that falls back to
     * the environment, which is exactly what skipping this does.
     */
    public function bootMail(): void
    {
        $this->app->afterResolving(MailManager::class, function (): void {
            try {
                $this->app->make(MailConfigurator::class)->apply();
            } catch (\Throwable) {
                // Environment stays in charge.
            }
        });

        View::composer('mail.*', MailLogoComposer::class);
    }

    /**
     * Sign-in providers come from Settings → Single sign-on. They are applied when the service
     * that lists and checks them is resolved, which the sign-in routes do before building a
     * Socialite driver, so nothing else pays for the read.
     */
    public function bootOAuth(): void
    {
        $this->app->afterResolving(OAuthAuthenticationService::class, function (): void {
            try {
                $this->app->make(OAuthConfigurator::class)->apply();
            } catch (\Throwable) {
                // Before the settings exist (a fresh install mid-migrate) config/oauth.php stands.
            }
        });
    }

    /**
     * Register the generic OpenID Connect Socialite driver so operators can federate against
     * any standards-compliant IdP by pointing `services.oidc.base_url` at its issuer. Socialite
     * ships no such driver, so we extend it with our own {@see OidcProvider}.
     */
    public function bootOidc(): void
    {
        $socialite = $this->app->make(Socialite::class);

        $socialite->extend('oidc', function () use ($socialite) {
            $config = config('services.oidc', []);

            $provider = $socialite->buildProvider(OidcProvider::class, $config);

            // OIDC scopes are operator-tunable (some IdPs want extra scopes to release claims),
            // but `openid` is mandatory. setScopes fully replaces the driver defaults so operators
            // retain control; we just fold `openid` back in unconditionally.
            $scopes = array_values(array_unique(array_merge(
                ['openid'],
                (array) ($config['scopes'] ?? ['profile', 'email']),
            )));

            return $provider->setScopes($scopes);
        });
    }

    /**
     * One budget per API token, across both token APIs.
     *
     * Keyed on the token rather than the address: an integration behind a NAT shares an
     * address with everything else on that network, and a leaked token used from many
     * addresses is still one budget. The panel's own browser session is not limited here;
     * the SPA polls, and its own sign-in endpoints carry the limits that protect it.
     *
     * An application token locked to an IP allowlist is not limited either. The limit is there
     * for a token that leaks, and one that only works from the integration's own hosts has
     * nowhere to leak to, while the integration it belongs to is exactly the caller a limit
     * gets in the way of. The allowlist is checked before this runs, so a request from
     * anywhere else is refused before it gets here.
     */
    public function bootRateLimits(): void
    {
        // Sharing a server says whether an email has an account, and can send an invite to one that
        // doesn't, so it's held to what a person would do by hand.
        // Each one can send an email, to any address.
        RateLimiter::for('email-change', fn (Request $request) => Limit::perHour(10)
            ->by('email-change:'.$request->user()?->getAuthIdentifier()));

        RateLimiter::for('sharing', function (Request $request) {
            $user = 'sharing:'.$request->user()?->getAuthIdentifier();

            return [
                Limit::perMinute(5)->by("{$user}:minute"),
                Limit::perHour(30)->by("{$user}:hour"),
            ];
        });

        RateLimiter::for('api-tokens', function (Request $request) {
            $token = $request->user()?->currentAccessToken();
            $perMinute = (int) config('convoy.api.rate_limit', 240);

            if (! $token instanceof PersonalAccessToken || $perMinute <= 0) {
                return Limit::none();
            }

            if ($token->type === ApiKeyType::APPLICATION && $token->isNetworkRestricted()) {
                return Limit::none();
            }

            return Limit::perMinute($perMinute)->by('token:'.$token->getKey());
        });
    }

    /**
     * An API token is told about a field its request has no rule for. The panel's own requests
     * aren't: a tab from before an update can send one that's gone.
     */
    public function bootStrictTokenRequests(): void
    {
        // Runs after Laravel's own callback, which has validated the request by then.
        $this->app->afterResolving(FormRequest::class, function (FormRequest $request): void {
            if (TokenRequest::is($request)) {
                $this->app->make(UnknownFields::class)->refuse($request);
            }
        });
    }

    public function bootRoute(): void
    {
        // Neither model is one of ours, which refuse a value that can't be an ID themselves (see
        // App\Models\Model::resolveRouteBindingQuery()). 18 digits always fit a bigint.
        Route::pattern('apiKey', '[0-9]{1,18}');
        Route::pattern('passkey', '[0-9]{1,18}');

        // Passkey extends the spatie/laravel-passkeys model (required by the package's
        // config), which sidesteps Laravel's implicit route-model binding — so bind it
        // explicitly, like `server` below.
        Route::bind('passkey', fn (string $value) => Passkey::query()->findOrFail($value));

        // By short uuid, uuid or id. Each is only compared with a value of its own shape: postgres
        // answers text that isn't a uuid, or a number too long for a bigint, with an error rather
        // than a miss.
        Route::bind('server', function (string $value) {
            return Server::query()
                ->where(function (Builder $query) use ($value): void {
                    $query->whereRaw('false')
                        // Stored lowercase, as a UUID prints; the full UUID matches in any case as a `uuid`.
                        ->when(strlen($value) === 8, fn (Builder $query) => $query->orWhere('uuid_short', strtolower($value)))
                        ->when(Str::isUuid($value), fn (Builder $query) => $query->orWhere('uuid', $value))
                        ->when(
                            ctype_digit($value) && strlen($value) <= 18,
                            fn (Builder $query) => $query->orWhere('id', (int) $value),
                        );
                })
                ->firstOrFail();
        });
    }
}

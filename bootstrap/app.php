<?php

use App\Exceptions\HasErrorCode;
use App\Http\Middleware\AdminAuthenticate;
use App\Http\Middleware\EnforceAccountSuspension;
use App\Http\Middleware\EnforceAdminPermissions;
use App\Http\Middleware\EnforceGuestAccess;
use App\Http\Middleware\EnforceTokenAbilities;
use App\Http\Middleware\EnforceTokenCreator;
use App\Http\Middleware\EnforceTokenNetworkRestrictions;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\HandleIdempotencyKeys;
use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\RecordSessionActivity;
use App\Http\Middleware\RefuseMalformedInput;
use App\Http\Middleware\RequireUserAccount;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SignAnchorResponse;
use App\Http\Middleware\StatelessTokenRequests;
use App\Models\Server;
use App\Support\Api\AccountTokenAbilities;
use App\Support\Locales;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders()
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            Route::middleware('web')->group(function () {
                Route::prefix('/api/auth')
                    ->group(base_path('routes/api-auth.php'));

                Route::middleware(['auth.session'])
                    ->group(base_path('routes/base.php'));

                // The client API accepts both the panel's web session and end-user personal
                // access tokens (Sanctum bearer). `web` is tried first, so a session request
                // authenticates without an access token (currentAccessToken() === null) and is
                // never ability-scoped; a bearer request resolves to a PersonalAccessToken and is.
                Route::middleware([
                    'auth:web,sanctum',
                    'throttle:api-tokens',
                    RequireUserAccount::class,
                    EnforceGuestAccess::class,
                    EnforceAccountSuspension::class,
                    EnforceTokenAbilities::class.':'.AccountTokenAbilities::class,
                    HandleIdempotencyKeys::class,
                ])->prefix('/api/client')
                    ->as('client.')
                    ->scopeBindings()
                    ->group(base_path('routes/api-client.php'));

                Route::middleware([
                    'auth',
                    EnforceGuestAccess::class,
                    EnforceAccountSuspension::class,
                    AdminAuthenticate::class,
                    EnforceAdminPermissions::class,
                ])
                    ->prefix('/api/admin')
                    ->as('admin.')
                    ->scopeBindings()
                    ->group(base_path('routes/api-admin.php'));
            });

            Route::middleware(['api'])->group(function () {
                // The Application API (external Bearer-token clients) shares the
                // exact same route definitions as the admin panel — one source
                // of truth. Session vs. token access is differentiated at the
                // guard (auth:sanctum here vs. web session on /api/admin), and
                // token-forbidden routes opt out via DenyApiTokenAccess.
                Route::middleware([
                    'auth:sanctum',
                    EnforceAccountSuspension::class,
                    AdminAuthenticate::class,
                    EnforceTokenCreator::class,
                    EnforceTokenNetworkRestrictions::class,
                    // After the allowlist: a token with one is not limited (see
                    // AppServiceProvider::bootRateLimits), so only an allowed address may count
                    // on that.
                    'throttle:api-tokens',
                    // Both gates apply: the token's abilities scope the credential, the actor's
                    // role scopes the account. A request needs to satisfy each.
                    EnforceAdminPermissions::class,
                    EnforceTokenAbilities::class,
                    // Last, so a replay is only ever served to a request that would have been
                    // let through to do the work in the first place.
                    HandleIdempotencyKeys::class,
                ])
                    ->prefix('/api/application')
                    ->as('application.')
                    ->scopeBindings()
                    ->group(base_path('routes/api-admin.php'));

                // Signed outside everything else on the group, so a throttled
                // or refused request gets a signed answer too.
                Route::middleware([SignAnchorResponse::class, SetLocale::class.':'.Locales::SOURCE])
                    ->prefix('/api/anchor')
                    ->as('anchor.')
                    ->group(base_path('routes/api-anchor.php'));

                Route::middleware(SetLocale::class.':'.Locales::SOURCE)
                    ->prefix('/api/provisioning')
                    ->as('provisioning.')
                    ->group(base_path('routes/api-provisioning.php'));
            });
        }
    )
    ->withMiddleware(function (Middleware $middleware) {
        // The panel has no route named `login`, which is where Laravel sends a page load whose
        // session has ended.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/auth/login');

        // The client API is served under the web group but also accepts Sanctum bearer tokens;
        // our CSRF middleware exempts genuine token requests (which browsers can't forge) while
        // keeping full CSRF protection for the session-cookie SPA. CSRF verification lives in the
        // web group, not the global stack, so `$middleware->replace()` would never reach it.
        $middleware->web(replace: [
            Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class => PreventRequestForgery::class,
        ]);

        // Track active web sessions (for the account "active sessions" list). Appended to the web
        // group so it runs after the session + auth are resolved; it self-skips token/anon requests.
        $middleware->web(append: RecordSessionActivity::class);

        // After the session starts, so it can read the signed-in person's language. The api
        // group is always English, since programs read its answers. So are the Anchor and
        // provisioning routes above.
        $middleware->web(append: SetLocale::class);
        $middleware->api(append: SetLocale::class.':'.Locales::SOURCE);

        // Outermost in the web group: it has to swap the session driver before StartSession
        // runs, and strip cookies after everything else has added them.
        $middleware->web(prepend: StatelessTokenRequests::class);

        // Ahead of every middleware Laravel sorts by priority, throttling included, which
        // would otherwise be moved in front of it and answer unsigned.
        $middleware->prependToPriorityList(HandlePrecognitiveRequests::class, SignAnchorResponse::class);

        // Ahead of the route bindings, which answer 404 for a record that doesn't exist: a role or
        // token without access to a resource gets a 403 either way, so it can't tell which records
        // exist. SetLocale comes first because their refusals are translated.
        $gates = [
            SetLocale::class,
            RequireUserAccount::class,
            EnforceGuestAccess::class,
            EnforceAccountSuspension::class,
            AdminAuthenticate::class,
            EnforceTokenCreator::class,
            EnforceTokenNetworkRestrictions::class,
        ];

        foreach (array_reverse($gates) as $gate) {
            $middleware->appendToPriorityList(AuthenticatesRequests::class, $gate);
        }

        $middleware->prependToPriorityList(SubstituteBindings::class, EnforceAdminPermissions::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnforceTokenAbilities::class);

        // Ahead of the whole global stack, so its own refusals (maintenance mode, a body that is
        // too large) are JSON too.
        $middleware->prepend(ForceJsonResponse::class);

        $middleware->append(RefuseMalformedInput::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // An API request without a session is a 401 whatever it says it accepts: there is no page
        // to send it to.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return $request->is('api/*')
                ? response()->json(['message' => $e->getMessage()], 401)
                : null;
        });

        // Surface a stable, machine-readable `code` for exceptions that opt in
        // via HasErrorCode. Nothing is auto-derived from the class name, so a
        // fork never leaks an exception it didn't explicitly code.
        $exceptions->render(function (HasErrorCode $e, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 400;
            $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->errorCode(),
            ], $status, $headers);
        });

        // Two requests that raced for one value, or a value the form request didn't look for.
        $exceptions->render(function (UniqueConstraintViolationException $e, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            $field = Arr::last($e->columns, fn (string $column) => $request->filled($column));

            if ($field === null) {
                return response()->json([
                    'message' => __('Another request changed the same thing at the same time. Try again.'),
                    'code' => 'conflict',
                ], Response::HTTP_CONFLICT);
            }

            $message = __('validation.unique', ['attribute' => str_replace('_', ' ', $field)]);

            return response()->json([
                'message' => $message,
                'errors' => [$field => [$message]],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        });

        // A request about a server whose node didn't answer. The connection error names the
        // node's address, so it stays in the log and only this goes out.
        $exceptions->render(function (ConnectionException $e, Request $request) {
            if (! $request->expectsJson() || ! $request->route('server') instanceof Server) {
                return null;
            }

            return response()->json([
                'message' => __("Convoy couldn't reach the server's node."),
                'code' => 'node_unreachable',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        });
    })->create();

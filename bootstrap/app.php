<?php

use App\Exceptions\HasCustomerMessage;
use App\Exceptions\HasErrorCode;
use App\Exceptions\HasErrorDetails;
use App\Exceptions\Http\Api\UnknownParameterException;
use App\Exceptions\Proxmox\NodeDownException;
use App\Exceptions\ServiceOutage;
use App\Http\Middleware\AdminAuthenticate;
use App\Http\Middleware\EnforceAccountSuspension;
use App\Http\Middleware\EnforceAdminPermissions;
use App\Http\Middleware\EnforceGuestAccess;
use App\Http\Middleware\EnforceTokenAbilities;
use App\Http\Middleware\EnforceTokenCreator;
use App\Http\Middleware\EnforceTokenNetworkRestrictions;
use App\Http\Middleware\FailFastOnDownNodes;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\HandleIdempotencyKeys;
use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\RecordSessionActivity;
use App\Http\Middleware\RefuseIgnoredListParameters;
use App\Http\Middleware\RefuseMalformedInput;
use App\Http\Middleware\RefuseUnreadFields;
use App\Http\Middleware\RefuseWhileNodeChangesPaused;
use App\Http\Middleware\RequireUserAccount;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SignAnchorResponse;
use App\Http\Middleware\StatelessTokenRequests;
use App\Models\Node;
use App\Models\Server;
use App\Services\Nodes\NodeReachability;
use App\Support\Api\AccountTokenAbilities;
use App\Support\Api\Area;
use App\Support\Api\ErrorCode;
use App\Support\Locales;
use App\Support\Viewer;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Arr;
use Spatie\QueryBuilder\Exceptions\InvalidQuery;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
                    RefuseWhileNodeChangesPaused::class.':client',
                    RefuseUnreadFields::class,
                    HandleIdempotencyKeys::class,
                    RefuseIgnoredListParameters::class,
                ])->prefix(Area::CLIENT->value)
                    ->as('client.')
                    ->scopeBindings()
                    ->group(base_path('routes/api-client.php'));

                Route::middleware([
                    'auth',
                    EnforceGuestAccess::class,
                    EnforceAccountSuspension::class,
                    AdminAuthenticate::class,
                    EnforceAdminPermissions::class,
                    RefuseWhileNodeChangesPaused::class.':admin',
                ])
                    ->prefix(Area::ADMIN->value)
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
                    // Ahead of the idempotency keys, which would go on answering with the refusal
                    // after the pause.
                    RefuseWhileNodeChangesPaused::class.':admin',
                    // Last, so a replay is only ever served to a request that would have been
                    // let through to do the work in the first place.
                    RefuseUnreadFields::class,
                    HandleIdempotencyKeys::class,
                    RefuseIgnoredListParameters::class,
                ])
                    ->prefix(Area::APPLICATION->value)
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
        $middleware->append(FailFastOnDownNodes::class);

        // The panel has no route named `login`, which is where Laravel sends a page load whose
        // session has ended.
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->is('api/*') ? null : '/auth/login');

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
        // A mistyped command or option. Artisan prints what's wrong with it, and in the containers,
        // which log to the terminal, a report put a stack trace above that.
        $exceptions->dontReport(ConsoleException::class);

        // The database or Redis is down.
        $exceptions->map(PDOException::class, fn (PDOException $e) => ServiceOutage::behind($e) ?? $e);
        $exceptions->map(RedisException::class, fn (RedisException $e) => ServiceOutage::behind($e) ?? $e);

        // An API request without a session is a 401 whatever it says it accepts: there is no page
        // to send it to.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return $request->is('api/*')
                ? response()->json(['message' => $e->getMessage()], 401)
                : null;
        });

        // A record that doesn't exist. The framework's own message names the model's class.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            // An address from before the version was part of it.
            if (($address = Area::withVersion($request->path())) !== null) {
                return response()->json([
                    'message' => __('This address needs a version: :address', ['address' => $address]),
                    'code' => 'api_version_missing',
                ], Response::HTTP_NOT_FOUND);
            }

            return $request->expectsJson() && $e->getPrevious() instanceof ModelNotFoundException
                ? response()->json(['message' => __('Not found')], Response::HTTP_NOT_FOUND)
                : null;
        });

        // Surface a stable, machine-readable `code` for exceptions that opt in
        // via HasErrorCode. Nothing is auto-derived from the class name, so a
        // fork never leaks an exception it didn't explicitly code.
        $exceptions->render(function (HasErrorCode $e, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : Response::HTTP_CONFLICT;
            $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

            $details = $e instanceof HasErrorDetails ? $e->errorDetails() : null;

            return response()->json([
                'message' => $e instanceof HasCustomerMessage && ! Viewer::isStaff() ? $e->customerMessage() : $e->getMessage(),
                'code' => $e->errorCode(),
                ...($details === null ? [] : ['details' => $details->toArray()]),
            ], $status, $headers);
        });

        // The status poll logs a node going down once. A request it turned away says nothing new.
        $exceptions->dontReport(NodeDownException::class);
        $exceptions->dontReportWhen(fn (Throwable $e) => app(NodeReachability::class)->isKnown($e));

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

        // A sort, filter or include the list doesn't have. The package answers 400 without saying
        // which parameter it was.
        $exceptions->render(fn (InvalidQuery $e, Request $request): ?JsonResponse => $request->expectsJson()
            ? UnknownParameterException::inQuery($e)->render($request)
            : null);

        // A request about a node that didn't answer. The connection error names the node's
        // address, so it stays in the log and only this goes out.
        $exceptions->render(function (ConnectionException $e, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            $node = $e instanceof NodeDownException ? $e->node : $request->route('node');

            $message = match (true) {
                $request->route('server') instanceof Server => __("Convoy couldn't reach the server's node."),
                // Only the admin area names nodes.
                $node instanceof Node && Area::of($request) !== Area::CLIENT => __("Convoy couldn't reach :node.", ['node' => $node->display_name]),
                $node instanceof Node => __("Convoy couldn't reach the node."),
                default => null,
            };

            return $message === null ? null : response()->json([
                'message' => $message,
                'code' => 'node_unreachable',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        });

        $exceptions->respond(fn (Response $response, Throwable $e, Request $request): Response => ErrorCode::complete($response, $request));
    })->create();

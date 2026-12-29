<?php

namespace App\Services\Audit;

use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Models\AuditLog;
use App\Models\User;
use App\Providers\AuditServiceProvider;
use App\Services\Auth\StaffSession;
use App\Services\Webhooks\WebhookDispatcher;
use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Writes audit entries. Reached through the {@see Audit} facade so call sites stay a
 * single readable line:
 *
 *     Audit::record(AuditEvent::SERVER_POWER_START, subject: $server, properties: ['signal' => 'start']);
 *
 * Scoped to the request (see {@see AuditServiceProvider}) because the batch counter
 * is per-request state.
 *
 * See docs/audit-log-plan.md for why this exists rather than spatie/laravel-activitylog.
 */
class AuditLogger
{
    /** Nesting depth of the current batch; the UUID is cleared when it returns to zero. */
    private int $batchDepth = 0;

    private ?string $batchUuid = null;

    public function __construct(
        private readonly AuthFactory $auth,
        private readonly Application $app,
        private readonly StaffSession $staffSession,
    ) {}

    /**
     * Records an action. Call this *after* the action has succeeded, or inside its transaction
     * where one exists — an action that rolls back must not leave an audit row behind.
     *
     * @param  Model|null  $subject  what was acted on; null only for panel-wide events like settings
     * @param  array<string, mixed>  $properties  event-specific detail, rendered by the frontend
     * @param  Model|null  $actor  overrides the authenticated user, for jobs and console commands
     */
    public function record(
        AuditEvent $event,
        ?Model $subject = null,
        array $properties = [],
        ?Model $actor = null,
    ): ?AuditLog {
        try {
            return $this->write($event, $subject, $properties, $actor);
        } catch (Throwable $exception) {
            $this->failed($event, $exception);

            return null;
        }
    }

    /**
     * An audit failure must never take down the action being audited. Outside production
     * it still throws, so a broken call site fails loudly in development and in tests.
     */
    private function failed(AuditEvent $event, Throwable $exception): void
    {
        if (config('app.env') !== 'production') {
            throw $exception;
        }

        Log::error('Failed to record audit entry', [
            'event' => $event->value,
            'exception' => $exception,
        ]);
    }

    /**
     * Records the same action on many subjects as one batch, written in one go. A webhook still
     * gets one event for each, from the queue.
     *
     * @param  Collection<int, array{subject: Model, properties: array<string, mixed>}>  $entries
     */
    public function recordMany(AuditEvent $event, Collection $entries): void
    {
        if ($entries->isEmpty()) {
            return;
        }

        try {
            $this->batch(function () use ($event, $entries): void {
                $now = now()->toImmutable();
                $first = AuditLog::query()->max('id') ?? 0;

                $entries
                    ->map(function (array $entry) use ($event, $now) {
                        $log = $this->build($event, $entry['subject'], $entry['properties'], null);
                        $log->created_at = $now;

                        return $log->getAttributes();
                    })
                    ->chunk(500)
                    ->each(fn (Collection $rows) => AuditLog::query()->insert($rows->all()));

                $this->app->make(WebhookDispatcher::class)->auditBatchRecorded($event, fn () => AuditLog::query()
                    ->where('batch', $this->batchUuid)
                    ->where('event', $event)
                    ->where('id', '>', $first)
                    ->pluck('id')
                    ->all());
            });
        } catch (Throwable $exception) {
            $this->failed($event, $exception);
        }
    }

    /**
     * Runs the callback with every entry recorded inside it sharing one batch UUID, so the UI can
     * collapse "deleted 12 rules" into a single line. Nests safely.
     */
    public function batch(Closure $callback): mixed
    {
        if ($this->batchDepth === 0) {
            $this->batchUuid = Uuid::uuid4()->toString();
        }

        $this->batchDepth++;

        try {
            return $callback();
        } finally {
            $this->batchDepth--;

            if ($this->batchDepth === 0) {
                $this->batchUuid = null;
            }
        }
    }

    private function write(
        AuditEvent $event,
        ?Model $subject,
        array $properties,
        ?Model $actor,
    ): AuditLog {
        $log = $this->build($event, $subject, $properties, $actor);
        $log->save();

        // Everything the audit log hears, a webhook can.
        $this->app->make(WebhookDispatcher::class)->auditRecorded($log);

        return $log;
    }

    private function build(
        AuditEvent $event,
        ?Model $subject,
        array $properties,
        ?Model $actor,
    ): AuditLog {
        $token = $this->apiToken();

        $log = new AuditLog([
            'event' => $event,
            'batch' => $this->batchUuid,
            'properties' => $properties,
            'api_token_id' => $token?->getKey(),
            // A copy, like actor_label: revoking the token deletes it and nulls the id above.
            'api_token_name' => $token !== null ? mb_substr((string) $token->name, 0, 255) : null,
            'ip' => $this->request()?->ip(),
            // Truncated rather than rejected: a hostile or merely eccentric UA string must not be
            // able to fail somebody's power action.
            'user_agent' => $this->userAgent(),
        ]);

        $actor ??= $this->auth->guard()->user();

        // Staff in somebody else's account act as themselves, and the entry says in whose.
        $staff = $actor instanceof User ? $this->staffSession->staff($actor) : null;

        if ($staff !== null) {
            $log->acted_as_id = $actor->getKey();
            $log->acted_as_label = $this->labelFor($actor);
            $actor = $staff;
        }

        if ($actor instanceof Model) {
            $log->actor()->associate($actor);
            $log->actor_label = $this->labelFor($actor);
            // Kept with the label, because the account can lose its role or be deleted later.
            $log->is_staff_actor = $staff !== null || ($actor instanceof User && $actor->isAdmin());
        }

        if ($subject !== null) {
            $log->subject()->associate($subject);
        }

        return $log;
    }

    /**
     * A human-readable snapshot of who acted, stored alongside the morph because the morph goes
     * null when the actor is deleted. Prefers the name, falls back to the email, and finally to a
     * type/id pair so the row is never anonymous.
     */
    private function labelFor(Model $actor): string
    {
        $label = $actor->getAttribute('name') ?? $actor->getAttribute('email');

        if (is_string($label) && $label !== '') {
            return mb_substr($label, 0, 255);
        }

        return class_basename($actor).'#'.$actor->getKey();
    }

    /**
     * The token behind this request, when there is one. Note that the resolved user may be a
     * SystemActor rather than a User (panel-wide application tokens); both use HasApiTokens, so
     * `currentAccessToken()` is available either way.
     */
    private function apiToken(): ?PersonalAccessToken
    {
        $user = $this->auth->guard()->user();

        if ($user === null) {
            return null;
        }

        // Sanctum types this as always returning a PersonalAccessToken, which it does not:
        // a session-authenticated request has none, and acting-as tests get a TransientToken
        // that is not a model and has no key. Widened back to the truth so the check below
        // is a real one -- taking the annotation at face value would put ->getKey() on null.
        /** @var mixed $token */
        $token = $user->currentAccessToken();

        // Only a real personal access token has an id and a name worth recording.
        return $token instanceof PersonalAccessToken ? $token : null;
    }

    private function userAgent(): ?string
    {
        $agent = $this->request()?->userAgent();

        return $agent === null ? null : mb_substr($agent, 0, 500);
    }

    /**
     * The HTTP request behind this action, or null when there isn't one.
     *
     * Gated on whether a route has actually been matched. Outside a real request the container
     * still hands back a synthetic Request whose ip() is 127.0.0.1 and whose REMOTE_ADDR is set,
     * and an audit trail claiming a scheduled prune came from localhost is worse than one that
     * records no IP at all. runningInConsole() cannot make this distinction (it is also true under
     * the test runner) and neither can REMOTE_ADDR; a resolved route can.
     */
    private function request(): ?Request
    {
        $request = $this->app->make(Request::class);

        return $request->route() === null ? null : $request;
    }
}

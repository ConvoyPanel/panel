<?php

namespace App\Http\Middleware;

use App\Models\SessionRecord;
use App\Models\User;
use App\Services\Auth\StaffSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records/refreshes the metadata for the current web session so it can be listed and revoked from
 * the account area (Laravel's own session listing needs the database driver; we run on Redis).
 * Also stamps the account's `last_active_at`, which outlives the session record and is what the
 * telemetry report's active-user counts read.
 *
 * Only touches authenticated, session-backed requests, and throttles writes to once per minute per
 * session so the SPA's frequent polling doesn't hammer the table.
 */
class RecordSessionActivity
{
    /** Don't rewrite a session row more than once per this many seconds. */
    private const THROTTLE_SECONDS = 60;

    public function __construct(private StaffSession $staffSession) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = $request->user();

        // Skip unauthenticated requests and Sanctum bearer-token callers (the client API accepts
        // both; only real web sessions belong in the list). What signed the request in decides,
        // not whether it has an `Authorization` header: a session request can carry one too, and
        // skipping those would leave a session that nobody can see or revoke.
        if (
            ! $user instanceof User
            || ! $request->hasSession()
            || $request->attributes->getBoolean(StatelessTokenRequests::ATTRIBUTE)
        ) {
            return $response;
        }

        // Sanctum annotates this as never null, which a session request is.
        /** @var mixed $token */
        $token = $user->currentAccessToken();

        if ($token !== null) {
            return $response;
        }

        $sessionId = $request->session()->getId();

        $record = SessionRecord::query()->firstOrNew(['session_id' => $sessionId]);

        if (
            $record->exists
            && $record->last_active_at->gt(Carbon::now()->subSeconds(self::THROTTLE_SECONDS))
        ) {
            return $response;
        }

        $now = Carbon::now();
        $staff = $this->staffSession->staff($user);

        $record->forceFill([
            'user_id' => $user->getAuthIdentifier(),
            'staff_id' => $staff?->id,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            'last_active_at' => $now,
        ])->save();

        // Staff looking at an account isn't its owner being there.
        if ($staff !== null) {
            return $response;
        }

        // Through the base query builder so `updated_at` stays what it means: the account was
        // edited. The same throttle applies across sessions, so a second tab adds no write.
        User::query()
            ->whereKey($user->getAuthIdentifier())
            ->where(fn ($query) => $query
                ->whereNull('last_active_at')
                ->orWhere('last_active_at', '<=', $now->copy()->subSeconds(self::THROTTLE_SECONDS)))
            ->toBase()
            ->update(['last_active_at' => $now]);

        return $response;
    }
}

<?php

namespace App\Http\Controllers\Client\Account;

use App\Data\User\SessionRecordData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Models\SessionRecord;
use App\Models\User;
use App\Services\Auth\SessionRevocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Spatie\LaravelData\DataCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class SessionRecordController
{
    public function __construct(
        private SessionRevocationService $revocation,
    ) {}

    public function index(Request $request)
    {
        $currentId = $request->session()->getId();
        $handler = $request->session()->getHandler();

        $records = SessionRecord::query()
            ->where('user_id', $request->user()->id)
            ->latest('last_active_at')
            ->get();

        // Reconcile against the session store: Redis is the source of truth for what's actually
        // logged in, so drop (and delete) any row whose underlying session has expired or been
        // evicted. This keeps the list from ever showing a session that no longer exists, and
        // self-heals the metadata table on read.
        [$live, $stale] = $records->partition(
            fn (SessionRecord $record) => $record->session_id === $currentId
                || $handler->read($record->session_id) !== ''
        );

        if ($stale->isNotEmpty()) {
            SessionRecord::query()->whereKey($stale->modelKeys())->delete();
        }

        return SessionRecordData::collect(
            $live->map(fn (SessionRecord $record) => SessionRecordData::fromModel($record, $currentId)),
            DataCollection::class,
        );
    }

    public function destroy(Request $request, SessionRecord $sessionRecord)
    {
        // 404 (not 403) on someone else's session, so a row id can't be probed.
        if ($sessionRecord->user_id !== $request->user()->id) {
            throw new NotFoundHttpException;
        }

        // Revoking the current session is just a logout; leave that to the logout endpoint so the
        // response can also clear the cookie.
        if ($sessionRecord->session_id === $request->session()->getId()) {
            abort(422, __('You cannot revoke the session you are currently using; log out instead.'));
        }

        // Kill the actual session in the store (Redis) so the other device is logged out, and drop
        // the metadata row — kept consistent by the shared revocation service.
        $ipAddress = $sessionRecord->ip_address;

        $this->revocation->revoke($sessionRecord);

        Audit::record(
            AuditEvent::ACCOUNT_SESSION_REVOKED,
            subject: $request->user(),
            properties: ['ip' => $ipAddress],
        );

        return response()->noContent();
    }

    /**
     * Signs out every device but this one.
     */
    public function destroyOthers(Request $request)
    {
        $user = $request->user();

        // A "remember me" cookie signs a device back in on its own, so revoking its session would
        // last only until its next request. A new remember token makes every such cookie useless,
        // as a password change does. Through the base query builder so `updated_at` stays what it
        // means: the account was edited.
        User::query()->whereKey($user->getKey())->toBase()->update(['remember_token' => Str::random(60)]);

        $count = $this->revocation->revokeOtherSessionsForUser($user, $request->session()->getId());

        Audit::record(
            AuditEvent::ACCOUNT_OTHER_SESSIONS_REVOKED,
            subject: $user,
            properties: ['count' => $count],
        );

        return response()->noContent();
    }
}

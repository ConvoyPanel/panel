<?php

namespace App\Services\Auth;

use App\Models\SessionRecord;
use App\Models\User;
use App\Services\Servers\ConsoleCloser;

/**
 * Revokes web sessions consistently across both stores: it destroys the underlying session in the
 * session store (Redis) *and* deletes its metadata row, so the two never drift. Shared by the
 * account "revoke session" endpoint and by user deletion (which would otherwise cascade-delete the
 * metadata rows while leaving live Redis sessions behind).
 */
class SessionRevocationService
{
    public function __construct(private ConsoleCloser $consoles) {}

    public function revoke(SessionRecord $record): void
    {
        app('session')->getHandler()->destroy($record->session_id);
        $record->delete();

        // A console stays open without the session that opened it.
        $this->consoles->forSession($record->session_id);
    }

    /**
     * Revoke every session belonging to a user. Call before the user row is deleted, while the
     * metadata rows (and thus their session ids) still exist.
     */
    public function revokeAllForUser(User $user): void
    {
        $this->revokeForUser($user);

        // Also the ones opened with an API token, which has no session.
        $this->consoles->forUser($user);
    }

    /**
     * Revoke every session belonging to a user except the one making the request, so an action can
     * evict every other device without logging the actor out of the tab they are performing it in.
     * Returns how many sessions it revoked.
     */
    public function revokeOtherSessionsForUser(User $user, string $exceptSessionId): int
    {
        return $this->revokeForUser($user, $exceptSessionId);
    }

    private function revokeForUser(User $user, ?string $exceptSessionId = null): int
    {
        $records = SessionRecord::query()
            ->where('user_id', $user->getKey())
            ->when($exceptSessionId !== null, fn ($query) => $query->where('session_id', '!=', $exceptSessionId))
            ->get();

        $records->each(fn (SessionRecord $record) => $this->revoke($record));

        return $records->count();
    }
}

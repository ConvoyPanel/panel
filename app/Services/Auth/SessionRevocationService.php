<?php

namespace App\Services\Auth;

use App\Models\SessionRecord;
use App\Models\User;
use App\Services\Servers\ConsoleCloser;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Revokes web sessions consistently across both stores: it destroys the underlying session in the
 * session store (Redis) *and* deletes its metadata row, so the two never drift. Shared by the
 * account "revoke session" endpoint and by user deletion (which would otherwise cascade-delete the
 * metadata rows while leaving live Redis sessions behind).
 *
 * Every revocation also gives the account a new remember token. A "remember me" cookie signs a
 * device back in on its own, and nothing records which session it belongs to, so a revoked
 * session would otherwise last only until the device's next request. The other devices stay
 * signed in: only their cookies stop working.
 */
class SessionRevocationService
{
    public function __construct(private ConsoleCloser $consoles) {}

    public function revoke(SessionRecord $record): void
    {
        $this->cycleRememberToken($record->user_id);
        $this->destroy($record);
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

    /** Takes somebody of the staff out of the accounts they are in with "Sign in as". */
    public function endStaffSessions(User $staff): void
    {
        SessionRecord::query()->where('staff_id', $staff->getKey())->get()
            ->each(fn (SessionRecord $record) => $this->destroy($record));
    }

    /**
     * Keep a session signed in after its account's password changed. `auth.session` compares the
     * password hash kept in the session with the account's, and signs out one that differs.
     */
    public function keepAfterPasswordChange(User $user, Session $session): void
    {
        $guard = Auth::guard('web');

        $session->put('password_hash_web', $guard->hashPasswordForCookie($user->getAuthPassword()));
    }

    private function revokeForUser(User $user, ?string $exceptSessionId = null): int
    {
        $this->cycleRememberToken($user->id);

        $records = SessionRecord::query()
            // With the ones in which they are in somebody else's account.
            ->where(fn ($query) => $query
                ->where('user_id', $user->getKey())
                ->orWhere('staff_id', $user->getKey()))
            ->when($exceptSessionId !== null, fn ($query) => $query->where('session_id', '!=', $exceptSessionId))
            ->get();

        $records->each(fn (SessionRecord $record) => $this->destroy($record));

        return $records->count();
    }

    private function destroy(SessionRecord $record): void
    {
        app('session')->getHandler()->destroy($record->session_id);
        $record->delete();

        // A console stays open without the session that opened it.
        $this->consoles->forSession($record->session_id);
    }

    /** Through the base query builder so `updated_at` stays what it means: the account was edited. */
    private function cycleRememberToken(int $userId): void
    {
        User::query()->whereKey($userId)->toBase()->update(['remember_token' => Str::random(60)]);
    }
}

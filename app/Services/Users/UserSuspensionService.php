<?php

namespace App\Services\Users;

use App\Enums\Server\SuspensionAction;
use App\Models\Server;
use App\Models\User;
use App\Services\Auth\SessionRevocationService;
use App\Services\Servers\ServerSuspensionService;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Throwable;

/**
 * Suspends an account and the servers it owns, and lifts both.
 *
 * The account is suspended first and on its own: signed out everywhere, its "remember me"
 * cookies made useless, and turned away at every sign-in and on every API by
 * AccountSuspension. Its servers follow one at a time, each stopped on its node. A server whose
 * node doesn't answer stays as it was and is reported back, so the admin knows which ones are
 * still running; suspending the account again retries them.
 *
 * Servers suspended this way are marked, so lifting the account's suspension lifts theirs and
 * leaves alone a server an admin had suspended on its own.
 */
class UserSuspensionService
{
    public function __construct(
        private ServerSuspensionService $servers,
        private SessionRevocationService $sessions,
    ) {}

    /**
     * @param  ?string  $reason  Shown to the owner on each server. Said again with another one, the
     *                           servers that were suspended with the account get that.
     * @return list<Server> The servers that couldn't be suspended.
     */
    public function suspend(User $user, ?User $by = null, ?string $reason = null): array
    {
        if (! $user->isSuspended()) {
            $user->forceFill(['suspended_at' => now(), 'remember_token' => Str::random(60)])->save();
        }

        $this->sessions->revokeAllForUser($user);

        $failed = [];

        $servers = $user->servers()
            ->where(fn (Builder $query) => $query
                ->whereNull('suspended_at')
                ->when($reason !== null, fn (Builder $query) => $query->orWhere('is_suspended_with_owner', true)))
            ->get();

        foreach ($servers as $server) {
            try {
                $this->servers->toggle($server, SuspensionAction::SUSPEND, $reason, $by);
                $server->forceFill(['is_suspended_with_owner' => true])->save();
            } catch (Throwable) {
                $failed[] = $server;
            }
        }

        return $failed;
    }

    /**
     * @return list<Server> The servers that couldn't be unsuspended.
     */
    public function unsuspend(User $user): array
    {
        $user->forceFill(['suspended_at' => null])->save();

        $failed = [];

        foreach ($user->servers()->where('is_suspended_with_owner', true)->get() as $server) {
            try {
                $this->servers->toggle($server, SuspensionAction::UNSUSPEND);
            } catch (Throwable) {
                $failed[] = $server;
            }
        }

        return $failed;
    }
}

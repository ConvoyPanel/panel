<?php

namespace App\Services\Auth;

use App\Http\Controllers\Auth\SsoController;
use App\Models\User;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;

/**
 * A browser session in which staff are signed in to somebody else's account, started by "Sign in
 * as" (see {@see SsoController}).
 *
 * The session keeps who that is, so that the audit log can say so, and the way back to their own
 * account. A link a billing system asks for is the customer's own way in, and starts an ordinary
 * session.
 */
class StaffSession
{
    private const KEY = 'staff_session';

    public function __construct(private Application $app) {}

    /**
     * Marks the session, before the account is signed in to.
     *
     * @param  bool  $canReturn  Whether the staff member was signed in in this browser. The link
     *                           opened anywhere else must not lead into their account.
     */
    public function begin(Request $request, User $staff, User $account, bool $canReturn): void
    {
        $request->session()->put(self::KEY, [
            'staff_id' => $staff->id,
            'account_id' => $account->id,
            'return' => $canReturn ? $this->fingerprint($staff) : null,
        ]);
    }

    /** Whoever of the staff is in this account, or null in an ordinary session. */
    public function staff(User $account): ?User
    {
        $session = $this->read();
        /** @var PersonalAccessToken|TransientToken|null $token */
        $token = $account->currentAccessToken();

        // A request can carry an API token beside the session cookie, and then acts as the token.
        return $session === null || $session['account_id'] !== $account->id || $token instanceof PersonalAccessToken
            ? null
            : User::query()->find($session['staff_id']);
    }

    /** The account to go back to, or null when it takes a sign-in: something about it changed since. */
    public function returnTo(User $account): ?User
    {
        $staff = $this->staff($account);
        $fingerprint = $this->read()['return'] ?? null;

        return $staff !== null
            && ! $staff->isSuspended()
            && $fingerprint !== null
            && hash_equals($fingerprint, $this->fingerprint($staff))
                ? $staff
                : null;
    }

    /**
     * Changes with the password, and whenever the account's sessions are revoked, which gives it a
     * new remember token.
     */
    private function fingerprint(User $staff): string
    {
        return hash_hmac('sha256', $staff->getAuthPassword().'|'.$staff->getRememberToken(), (string) config('app.key'));
    }

    /** @return ?array{staff_id: int, account_id: int, return: ?string} */
    private function read(): ?array
    {
        $request = $this->app->make(Request::class);

        return $request->hasSession() ? $request->session()->get(self::KEY) : null;
    }
}

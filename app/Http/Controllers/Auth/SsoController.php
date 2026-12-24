<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Rules\PanelPath;
use App\Services\Auth\StaffSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class SsoController
{
    public function __construct(private StaffSession $staffSession) {}

    /**
     * Consume a signed SSO deep link and start a web session for the target user.
     *
     * The signature covers the whole URL, so the user, the nonce and the page to open are the
     * ones the link was minted with. A link that no longer works leads to the sign-in page, which
     * says why (see `linkErrorMessage` in the front end).
     */
    public function consume(Request $request, string $uuid): RedirectResponse
    {
        if (! URL::hasCorrectSignature($request)) {
            return $this->refuse('link_invalid');
        }

        $page = $request->query('redirect');
        $page = PanelPath::matches($page) ? $page : '/';

        if (! URL::signatureHasNotExpired($request)) {
            return $this->finish($uuid, $page) ?? $this->refuse('link_expired', $page);
        }

        // Single-use: Cache::add is an atomic SETNX, so the first request wins and any replay of
        // the same (still-signed, still-unexpired) link finds the nonce already burned. The TTL
        // outlives the signature so a consumed nonce can't be reused even at the edge of expiry.
        $nonce = (string) $request->query('nonce');

        if ($nonce === '' || ! Cache::add("sso-nonce:{$nonce}", true, now()->addSeconds(config('sso.link_ttl') + 60))) {
            return $this->finish($uuid, $page) ?? $this->refuse('link_used', $page);
        }

        $user = Str::isUuid($uuid) ? User::where('uuid', '=', $uuid)->first() : null;

        if (! $user instanceof User) {
            return $this->refuse('link_invalid');
        }

        if ($user->isSuspended()) {
            return $this->refuse('account_suspended');
        }

        // In the link when staff made it for themselves, with "Sign in as".
        $staff = User::query()->whereKeyNot($user->id)->find($request->integer('admin'));
        $signedIn = Auth::user();
        // From one account they are in to the next leads back to their own as well.
        $isOwnBrowser = $staff !== null && $signedIn instanceof User
            && ($this->staffSession->returnTo($signedIn) ?? $signedIn)->is($staff);

        // Whoever is signed in on this browser (usually the admin who minted the link) is signed
        // out first, so nothing of their session carries over into the user's but who they are.
        if (Auth::check()) {
            Auth::logout();
        }
        $request->session()->invalidate();

        if ($staff !== null) {
            $this->staffSession->begin($request, $staff->refresh(), $user, $isOwnBrowser);
        }

        Auth::loginUsingId($user->id);

        $request->session()->regenerateToken();

        // Audit trail: SSO bypasses password/2FA, so record every successful consumption.
        Log::channel(config('sso.audit_channel'))->info('SSO deep link consumed', [
            'user_id' => $user->id,
            'user_uuid' => $user->uuid,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->to($page);
    }

    /** Going back to a spent link, or reloading it, in the browser it signed in opens its page. */
    private function finish(string $uuid, string $page): ?RedirectResponse
    {
        return Auth::user()?->uuid === $uuid ? redirect()->to($page) : null;
    }

    private function refuse(string $code, string $page = '/'): RedirectResponse
    {
        return redirect()->to('/auth/login?'.http_build_query(array_filter([
            'link_error' => $code,
            'redirect' => $page === '/' ? null : $page,
        ])));
    }
}

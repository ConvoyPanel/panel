<?php

namespace App\Http\Controllers\Auth;

use App\Auth\AccountSuspension;
use App\Exceptions\Http\RefusedException;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SsoController
{
    /** The request attribute holding the id of the admin who is signing in as the user, if one is. */
    public const string ADMIN_ATTRIBUTE = 'sso_admin_id';

    /**
     * Consume a signed SSO deep link and start a web session for the target user.
     *
     * The `signed` middleware has already verified the HMAC and expiry, so the URL is authentic
     * and unexpired here. This method enforces single use (the nonce is burned on first hit) and
     * resolves the user by uuid before logging them in.
     */
    public function consume(Request $request, string $uuid)
    {
        // Single-use: Cache::add is an atomic SETNX, so the first request wins and any replay of
        // the same (still-signed, still-unexpired) link finds the nonce already burned. The TTL
        // outlives the signature so a consumed nonce can't be reused even at the edge of expiry.
        $nonce = (string) $request->query('nonce');

        if ($nonce === '' || ! Cache::add("sso-nonce:{$nonce}", true, now()->addSeconds(config('sso.link_ttl') + 60))) {
            throw RefusedException::unauthorized('sso_link_invalid', __('This single sign-on link has already been used or is invalid.'));
        }

        $user = Str::isUuid($uuid) ? User::where('uuid', '=', $uuid)->first() : null;

        if (! $user instanceof User) {
            throw RefusedException::unauthorized('user_not_found', __('The single sign-on link references an unknown user.'));
        }

        if ($user->isSuspended()) {
            throw RefusedException::unauthorized('account_suspended', AccountSuspension::message());
        }

        // Whoever is signed in on this browser (usually the admin who minted the link) is signed
        // out first, so nothing of their session carries over into the user's.
        if (Auth::check()) {
            Auth::logout();
        }
        $request->session()->invalidate();

        // The sign-in is recorded with who it really was (see AuditAuthenticationSubscriber).
        $request->attributes->set(self::ADMIN_ATTRIBUTE, $request->integer('admin') ?: null);

        Auth::loginUsingId($user->id);

        $request->session()->regenerateToken();

        // Audit trail: SSO bypasses password/2FA, so record every successful consumption.
        Log::channel(config('sso.audit_channel'))->info('SSO deep link consumed', [
            'user_id' => $user->id,
            'user_uuid' => $user->uuid,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->route('index');
    }
}

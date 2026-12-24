<?php

namespace App\Http\Controllers\Auth;

use App\Auth\IdentityConfirmation;
use App\Auth\PendingOAuthLink;
use App\Auth\SecondFactorChallenge;
use App\Enums\Admin\AdminPermission;
use App\Exceptions\HasErrorCode;
use App\Exceptions\Http\Auth\OAuthAccountLinkRequiredException;
use App\Models\Server;
use App\Models\User;
use App\Services\Auth\OAuthAuthenticationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;

/**
 * Convoy as an OAuth/OIDC Relying Party. A logged-out user federates to sign in; a logged-in user
 * federates to *link* the provider to their existing account. Both directions funnel through the
 * same provider redirect → callback pair; the callback branches on the current auth state.
 *
 * A link is a lasting way into the account that skips its password, so it takes what the other
 * credentials take. Starting one from the account page needs a confirmed identity. A sign-in whose
 * email matches an account it isn't linked to links only after the account's own sign-in
 * ({@see PendingOAuthLink}), unless the provider's email addresses are trusted. A sign-in to an
 * account with a second factor goes on to that challenge, like a password sign-in.
 *
 * These are browser-redirect endpoints, so failures are surfaced by redirecting back to the SPA
 * with an `oauth_error` code the frontend renders — not as JSON (the exception render hook only
 * fires for `expectsJson()` requests).
 */
class OAuthController
{
    private const LOGIN_PATH = '/auth/login';

    private const ACCOUNT_SECURITY_PATH = '/account/security';

    /** Where the account page's link start waits for the provider's callback. */
    private const LINK_SESSION_KEY = 'oauth.link';

    /**
     * How long a link started with a confirmed identity waits for the callback, in seconds. Longer
     * than the confirmation window, so a slow sign-in at the provider doesn't lose it.
     */
    private const LINK_LIFETIME = 600;

    public function __construct(
        private readonly OAuthAuthenticationService $service,
    ) {}

    /**
     * Kick off the provider handshake. Signed out, it remembers where the SPA wanted to land so
     * the callback can honor it after a successful login. Signed in, it starts a link, which
     * needs a confirmed identity.
     */
    public function redirect(Request $request, string $provider): SymfonyRedirectResponse
    {
        $this->service->ensureEnabled($provider);

        if (Auth::check()) {
            if (! IdentityConfirmation::isConfirmed($request->session())) {
                return $this->failLink('identity_not_confirmed');
            }

            $request->session()->put(self::LINK_SESSION_KEY, [
                'user_id' => Auth::id(),
                'provider' => $provider,
                'expires_at' => now()->addSeconds(self::LINK_LIFETIME)->timestamp,
            ]);

            return Socialite::driver($provider)->redirect();
        }

        $intended = (string) $request->query('intended', '');
        // Only same-origin relative paths — never an absolute URL an attacker could smuggle in as
        // an open-redirect after login.
        $request->session()->put(
            'oauth.intended',
            str_starts_with($intended, '/') && ! str_starts_with($intended, '//') ? $intended : '/',
        );

        return Socialite::driver($provider)->redirect();
    }

    /**
     * Handle the provider's redirect back. Logged-in → link; logged-out → login/provision.
     */
    public function callback(Request $request, string $provider): RedirectResponse
    {
        $this->service->ensureEnabled($provider);

        try {
            $socialiteUser = Socialite::driver($provider)->user();
        } catch (InvalidStateException) {
            // Stale/forged state (e.g. the user sat on the provider page past the session, or an
            // out-of-band callback). Not an error worth a stack trace — send them back to retry.
            return $this->failLogin('oauth_invalid_state');
        }

        if (Auth::check()) {
            return $this->handleLink($request, $provider, $socialiteUser);
        }

        return $this->handleLogin($request, $provider, $socialiteUser);
    }

    private function handleLogin(Request $request, string $provider, \Laravel\Socialite\Contracts\User $socialiteUser): RedirectResponse
    {
        try {
            $user = $this->service->resolveForLogin($provider, $socialiteUser);
        } catch (OAuthAccountLinkRequiredException $e) {
            return $this->holdForSignIn($request, $provider, $socialiteUser, $e->user);
        } catch (HasErrorCode $e) {
            return $this->failLogin($e->errorCode());
        }

        if ($user->isSuspended()) {
            return $this->failLogin('account_suspended');
        }

        // Signing in through another identity doesn't complete a link held for this browser.
        PendingOAuthLink::forget($request->session());

        $intended = (string) $request->session()->pull('oauth.intended', '/');
        $intended = $intended === '' ? '/' : $intended;

        // The provider stands in for the password, never for the account's own second factor.
        if ($user->hasEnabledSecondFactor()) {
            SecondFactorChallenge::start($request->session(), $user);

            return redirect()->to(SecondFactorChallenge::PATH.($intended === '/' ? '' : '?'.http_build_query([
                'redirect' => $intended,
            ])));
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->to($intended === '/' ? $this->landingPath($user) : $intended);
    }

    /** The rule of features/auth/landing.ts, for a sign-in that ends here instead of in the SPA. */
    private function landingPath(User $user): string
    {
        return $user->hasAdminPermission(AdminPermission::OVERVIEW_READ) && Server::query()->ownedBy($user)->doesntExist()
            ? '/admin'
            : '/';
    }

    /**
     * Send the identity's owner to the login page to sign in to the account its email matched.
     * The identity waits in the session and is linked by that sign-in.
     */
    private function holdForSignIn(Request $request, string $provider, \Laravel\Socialite\Contracts\User $socialiteUser, User $user): RedirectResponse
    {
        if ($user->isSuspended()) {
            return $this->failLogin('account_suspended');
        }

        PendingOAuthLink::hold($request->session(), $user, $provider, $socialiteUser);

        $intended = (string) $request->session()->pull('oauth.intended', '/');

        return redirect()->to(self::LOGIN_PATH.'?'.http_build_query(array_filter([
            'oauth_link' => $provider,
            'email' => $user->email,
            'redirect' => $intended !== '/' && $intended !== '' ? $intended : null,
        ])));
    }

    private function handleLink(Request $request, string $provider, \Laravel\Socialite\Contracts\User $socialiteUser): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $request->session()->forget('oauth.intended');

        // Started by this account, for this provider, with a confirmed identity, and not long ago.
        // A callback that arrives in a signed-in session any other way links nothing.
        $link = $request->session()->pull(self::LINK_SESSION_KEY);

        if (! is_array($link)
            || (int) ($link['user_id'] ?? 0) !== $user->id
            || ($link['provider'] ?? null) !== $provider
            || (int) ($link['expires_at'] ?? 0) <= now()->timestamp) {
            return $this->failLink('identity_not_confirmed');
        }

        try {
            $this->service->linkToUser($user, $provider, $socialiteUser);
        } catch (HasErrorCode $e) {
            return $this->failLink($e->errorCode());
        }

        return redirect()->to(self::ACCOUNT_SECURITY_PATH.'?oauth_linked='.$provider);
    }

    private function failLogin(string $code): RedirectResponse
    {
        return redirect()->to(self::LOGIN_PATH.'?oauth_error='.$code);
    }

    private function failLink(string $code): RedirectResponse
    {
        return redirect()->to(self::ACCOUNT_SECURITY_PATH.'?oauth_error='.$code);
    }
}

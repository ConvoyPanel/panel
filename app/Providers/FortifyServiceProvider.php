<?php

namespace App\Providers;

use App\Actions\Auth\DisableAuthenticator;
use App\Actions\Auth\EnableAuthenticator;
use App\Actions\Auth\EnsureAccountIsNotSuspended;
use App\Actions\Auth\EnsureGuestAccessIsEnabled;
use App\Actions\Auth\LinkPendingOAuthIdentity;
use App\Actions\Auth\RedirectIfSecondFactorAuthenticatable;
use App\Auth\AuthenticatorCodes;
use App\Auth\PendingOAuthLink;
use App\Http\Requests\Auth\SecondFactorLoginRequest;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\CanonicalizeUsername;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnsureLoginIsNotThrottled;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use PragmaRX\Google2FA\Google2FA;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(EnableTwoFactorAuthentication::class, EnableAuthenticator::class);
        $this->app->bind(DisableTwoFactorAuthentication::class, DisableAuthenticator::class);
        // Fortify's challenge controller type-hints the parent, so the binding is
        // what gets our subclass injected. See SecondFactorLoginRequest.
        $this->app->bind(TwoFactorLoginRequest::class, SecondFactorLoginRequest::class);
        $this->app->singleton(TwoFactorAuthenticationProvider::class, fn ($app): AuthenticatorCodes => new AuthenticatorCodes(
            $app->make(Google2FA::class),
            $app->make(Repository::class),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::ignoreRoutes();

        Fortify::authenticateThrough(fn (): array => array_filter([
            config('fortify.limiters.login') ? null : EnsureLoginIsNotThrottled::class,
            config('fortify.lowercase_usernames') ? CanonicalizeUsername::class : null,
            Features::enabled(Features::twoFactorAuthentication())
                ? RedirectIfSecondFactorAuthenticatable::class
                : null,
            AttemptToAuthenticate::class,
            // After the credentials are proven, so refusing a locked-out guest cannot be used to
            // discover which addresses have accounts.
            EnsureGuestAccessIsEnabled::class,
            EnsureAccountIsNotSuspended::class,
            PrepareAuthenticatedSession::class,
            LinkPendingOAuthIdentity::class,
        ]));

        // The authenticator challenge is Fortify's controller, so its event is the seam. It fires
        // once a code or recovery code is accepted, right before the challenged user is signed in.
        Event::listen(ValidTwoFactorAuthenticationCodeProvided::class, function (ValidTwoFactorAuthenticationCodeProvided $event) {
            $request = request();

            if ($request->hasSession()) {
                PendingOAuthLink::complete($request->session(), $event->user);
            }
        });

        RateLimiter::for('login', function (Request $request) {
            // Not a string on a malformed request, which validation refuses after this.
            $email = $request->input('email');
            $email = is_string($email) ? mb_strtolower($email) : '';

            return Limit::perMinute(20)->by($email.$request->ip());
        });

        // Checks of the signed-in account's own password (or passkey): confirming an identity and
        // changing the password. One budget for both, so a stolen session can't guess the password
        // at one after running out at the other.
        RateLimiter::for('identity', function (Request $request) {
            return Limit::perMinute(10)->by('identity:'.$request->user()?->getAuthIdentifier());
        });

        // Per client rather than per address: every request can send an email, so the cap is on
        // how many one client can send, whichever addresses it names. The broker separately
        // holds each account to one link a minute.
        RateLimiter::for('password-reset', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(20)->by($request->session()->get('login.id'));
        });
    }
}

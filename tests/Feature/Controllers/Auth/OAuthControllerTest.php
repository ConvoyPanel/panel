<?php

use App\Auth\PendingOAuthLink;
use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\User;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;
use PragmaRX\Google2FA\Google2FA;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;

/** Enable a provider the way an operator would, on Settings → Single sign-on. */
function enableProvider(string $provider = 'google'): void
{
    oauthSettings([
        "{$provider}_enabled" => true,
        "{$provider}_client_id" => 'client-id',
        "{$provider}_client_secret" => 'client-secret',
    ]);
}

/** Build the Socialite user the provider would hand back. */
function socialiteUser(string $id = '1001', string $email = 'jane@example.com', bool $verified = true): SocialiteUser
{
    $user = new SocialiteUser;
    $user->id = $id;
    $user->name = 'Jane Doe';
    $user->email = $email;
    $user->user = ['email_verified' => $verified];

    return $user;
}

/** Stub Socialite's driver so `->user()` returns our fake (or throws), and `->redirect()` goes to the provider. */
function fakeSocialiteCallback(SocialiteUser|Throwable $result, string $provider = 'google'): void
{
    $driver = Mockery::mock(AbstractProvider::class);
    $driver->shouldReceive('redirect')->andReturn(redirect('https://accounts.example.test/authorize'));

    if ($result instanceof Throwable) {
        $driver->shouldReceive('user')->andThrow($result);
    } else {
        $driver->shouldReceive('user')->andReturn($result);
    }

    Socialite::shouldReceive('driver')->with($provider)->andReturn($driver);
}

/** An account with a confirmed authenticator app. Returns the account and its TOTP secret. */
function userWithAuthenticator(array $attributes = []): array
{
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $user = User::factory()->create([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-one'])),
        'two_factor_confirmed_at' => now(),
        ...$attributes,
    ]);

    return [$user, $secret];
}

/** The redirect the callback gives an identity whose email matches an account it isn't linked to. */
function linkRequiredRedirect(string $provider, string $email): string
{
    return '/auth/login?'.http_build_query(['oauth_link' => $provider, 'email' => $email]);
}

it('redirects an unknown/disabled provider to a 404', function (): void {
    // google not enabled in config for this test
    $this->get('/api/auth/oauth/google/redirect')->assertNotFound();
});

it('starts the provider handshake and remembers the intended path', function (): void {
    enableProvider();

    $driver = Mockery::mock(AbstractProvider::class);
    $driver->shouldReceive('redirect')->andReturn(redirect('https://accounts.example.test/authorize'));
    Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

    $this->get('/api/auth/oauth/google/redirect?intended=/servers')
        ->assertRedirect('https://accounts.example.test/authorize');

    expect(session('oauth.intended'))->toBe('/servers');
});

it('ignores an absolute intended URL (open-redirect guard)', function (): void {
    enableProvider();

    $driver = Mockery::mock(AbstractProvider::class);
    $driver->shouldReceive('redirect')->andReturn(redirect('https://accounts.example.test/authorize'));
    Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

    $this->get('/api/auth/oauth/google/redirect?intended=https://evil.test')->assertRedirect();

    expect(session('oauth.intended'))->toBe('/');
});

it('logs in through an existing connection', function (): void {
    enableProvider();
    $user = User::factory()->create();
    $user->oauthConnections()->create([
        'provider' => 'google',
        'provider_id' => '1001',
    ]);

    fakeSocialiteCallback(socialiteUser());

    $this->get('/api/auth/oauth/google/callback')->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('sends an admin without servers to the admin console', function (): void {
    enableProvider();
    [$admin, , $server] = createServerModel();
    $admin->update(['admin_role_id' => User::superadminRoleId()]);
    $admin->oauthConnections()->create(['provider' => 'google', 'provider_id' => '1001']);

    fakeSocialiteCallback(socialiteUser());
    $this->get('/api/auth/oauth/google/callback')->assertRedirect('/');

    auth()->logout();
    $server->delete();
    fakeSocialiteCallback(socialiteUser());
    $this->get('/api/auth/oauth/google/callback')->assertRedirect('/admin');

    // The page the sign-in started from still wins.
    auth()->logout();
    fakeSocialiteCallback(socialiteUser());
    $this->withSession(['oauth.intended' => '/account'])
        ->get('/api/auth/oauth/google/callback')
        ->assertRedirect('/account');
});

it('asks an account with a second factor for it after the provider', function (): void {
    enableProvider();
    [$user, $secret] = userWithAuthenticator();
    $user->oauthConnections()->create(['provider' => 'google', 'provider_id' => '1001']);

    fakeSocialiteCallback(socialiteUser());

    $this->withSession(['oauth.intended' => '/servers/abc?tab=1'])
        ->get('/api/auth/oauth/google/callback')
        ->assertRedirect('/auth/login/authenticator?redirect=%2Fservers%2Fabc%3Ftab%3D1')
        ->assertSessionHas('login.id', $user->id);
    $this->assertGuest();

    $this->postJson('/api/auth/authenticator/verify-challenge', ['code' => '000000'])->assertUnprocessable();
    $this->assertGuest();

    $this->postJson('/api/auth/authenticator/verify-challenge', [
        'code' => app(Google2FA::class)->getCurrentOtp($secret),
    ])->assertNoContent();
    $this->assertAuthenticatedAs($user);
});

it('asks an account with a passkey for it after a provider trusted by email', function (): void {
    enableProvider();
    oauthSettings(['google_trust_email' => true]);
    $user = User::factory()->create(['email' => 'jane@example.com']);
    secondFactorPasskey($user);

    fakeSocialiteCallback(socialiteUser(email: 'jane@example.com', verified: true));

    $this->get('/api/auth/oauth/google/callback')->assertRedirect('/auth/login/authenticator');
    $this->assertGuest();
});

it('signs in and links by verified email when the provider\'s email addresses are trusted', function (): void {
    enableProvider();
    oauthSettings(['google_trust_email' => true]);
    // No exception for admins: trusting a provider's email addresses covers every account.
    $user = User::factory()->create(['email' => 'jane@example.com', 'is_root_admin' => true]);

    fakeSocialiteCallback(socialiteUser(email: 'jane@example.com', verified: true));

    $this->get('/api/auth/oauth/google/callback')->assertRedirect('/admin');
    $this->assertAuthenticatedAs($user);

    $this->assertDatabaseHas('oauth_connections', [
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => '1001',
    ]);

    $log = AuditLog::query()->forEvent(AuditEvent::ACCOUNT_OAUTH_CONNECTION_CREATED)->sole();
    expect($log->subject_id)->toBe($user->id)
        ->and($log->properties)->toMatchArray(['provider' => 'google', 'method' => 'trusted-email']);
});

it('trusts email addresses only from the providers it is turned on for', function (): void {
    enableProvider();
    oauthSettings(['github_trust_email' => true]);
    User::factory()->create(['email' => 'jane@example.com']);

    fakeSocialiteCallback(socialiteUser(email: 'jane@example.com'));

    $this->get('/api/auth/oauth/google/callback')
        ->assertRedirect(linkRequiredRedirect('google', 'jane@example.com'));
    $this->assertGuest();
});

it('does not link by email when the provider email is unverified', function (): void {
    enableProvider();
    oauthSettings(['google_trust_email' => true, 'registration' => false]);
    User::factory()->create(['email' => 'jane@example.com']);

    fakeSocialiteCallback(socialiteUser(email: 'jane@example.com', verified: false));

    $this->get('/api/auth/oauth/google/callback')
        ->assertRedirect('/auth/login?oauth_error=oauth_account_not_provisioned');
    $this->assertGuest();
});

it('refuses an unknown identity when registration is disabled', function (): void {
    enableProvider();
    oauthSettings(['registration' => false]);

    fakeSocialiteCallback(socialiteUser(email: 'nobody@example.com'));

    $this->get('/api/auth/oauth/google/callback')
        ->assertRedirect('/auth/login?oauth_error=oauth_account_not_provisioned');
    $this->assertGuest();
    $this->assertDatabaseCount('users', 0);
});

it('provisions a new non-admin user when registration is enabled', function (): void {
    enableProvider();
    oauthSettings(['registration' => true]);

    fakeSocialiteCallback(socialiteUser(email: 'new@example.com', verified: true));

    $this->get('/api/auth/oauth/google/callback')->assertRedirect('/');

    // A federated sign-in never confers admin access, and the account it creates is a real
    // customer rather than somebody a server was shared with.
    $this->assertDatabaseHas('users', [
        'email' => 'new@example.com',
        'admin_role_id' => null,
        'type' => 'standard',
    ]);
    $user = User::where('email', 'new@example.com')->firstOrFail();
    $this->assertAuthenticatedAs($user);
    expect($user->email_verified_at)->not->toBeNull()
        ->and($user->isAdmin())->toBeFalse();
});

it('does not provision from an unverified email even with registration on', function (): void {
    enableProvider();
    oauthSettings(['registration' => true]);

    fakeSocialiteCallback(socialiteUser(email: 'spoof@example.com', verified: false));

    $this->get('/api/auth/oauth/google/callback')
        ->assertRedirect('/auth/login?oauth_error=oauth_account_not_provisioned');
    $this->assertGuest();
    $this->assertDatabaseCount('users', 0);
});

it('sends the user back to login on invalid oauth state', function (): void {
    enableProvider();

    fakeSocialiteCallback(new InvalidStateException);

    $this->get('/api/auth/oauth/google/callback')
        ->assertRedirect('/auth/login?oauth_error=oauth_invalid_state');
    $this->assertGuest();
});

describe('connecting a provider from the account page', function (): void {
    it('needs a confirmed identity to start', function (): void {
        enableProvider();
        $user = User::factory()->create();
        Socialite::shouldReceive('driver')->never();

        $this->actingAs($user)
            ->get('/api/auth/oauth/google/redirect')
            ->assertRedirect('/account/security?oauth_error=identity_not_confirmed');

        expect(session()->has('oauth.link'))->toBeFalse();
    });

    it('links a provider to the signed-in user', function (): void {
        enableProvider();
        $user = User::factory()->create();

        fakeSocialiteCallback(socialiteUser(id: '2002'));

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->get('/api/auth/oauth/google/redirect')
            ->assertRedirect('https://accounts.example.test/authorize');

        $this->get('/api/auth/oauth/google/callback')
            ->assertRedirect('/account/security?oauth_linked=google');

        $this->assertDatabaseHas('oauth_connections', [
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_id' => '2002',
        ]);

        expect(AuditLog::query()->forEvent(AuditEvent::ACCOUNT_OAUTH_CONNECTION_CREATED)->sole()->properties)
            ->toMatchArray(['provider' => 'google', 'method' => 'account']);
    });

    it('links nothing on a callback that no confirmed start asked for', function (): void {
        enableProvider();
        $user = User::factory()->create();

        fakeSocialiteCallback(socialiteUser(id: '2002'));

        // A live session alone, even a confirmed one, doesn't take a callback it didn't start.
        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->get('/api/auth/oauth/google/callback')
            ->assertRedirect('/account/security?oauth_error=identity_not_confirmed');

        $this->assertDatabaseCount('oauth_connections', 0);
    });

    it('links nothing once the start has lapsed', function (): void {
        enableProvider();
        $user = User::factory()->create();

        fakeSocialiteCallback(socialiteUser(id: '2002'));

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->get('/api/auth/oauth/google/redirect');

        $this->travel(11)->minutes();

        $this->get('/api/auth/oauth/google/callback')
            ->assertRedirect('/account/security?oauth_error=identity_not_confirmed');

        $this->assertDatabaseCount('oauth_connections', 0);
    });

    it('conflicts when linking an identity already owned by another user', function (): void {
        enableProvider();
        $owner = User::factory()->create();
        $owner->oauthConnections()->create(['provider' => 'google', 'provider_id' => '2002']);
        $other = User::factory()->create();

        fakeSocialiteCallback(socialiteUser(id: '2002'));

        $this->actingAs($other)
            ->withSession(confirmedSession())
            ->get('/api/auth/oauth/google/redirect');

        $this->get('/api/auth/oauth/google/callback')
            ->assertRedirect('/account/security?oauth_error=oauth_identity_already_linked');

        // Ownership unchanged.
        $this->assertDatabaseHas('oauth_connections', [
            'provider_id' => '2002',
            'user_id' => $owner->id,
        ]);
    });
});

it('links by verified email whatever case the provider sends it in', function (): void {
    enableProvider();
    oauthSettings(['google_trust_email' => true]);
    $user = User::factory()->create(['email' => 'jane@example.com']);

    fakeSocialiteCallback(socialiteUser(email: 'Jane@Example.com', verified: true));

    $this->get('/api/auth/oauth/google/callback')->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
    $this->assertDatabaseHas('oauth_connections', ['user_id' => $user->id, 'email' => 'jane@example.com']);
});

describe('an identity whose email matches an account it is not linked to', function (): void {
    it('gets no session, even asserting a Superadmin\'s verified email', function (): void {
        // The QA case: an identity provider the operator turned on asserts root's address.
        enableProvider('oidc');
        [$root] = userWithAuthenticator(['email' => 'root@example.com', 'is_root_admin' => true]);

        fakeSocialiteCallback(socialiteUser(id: 'attacker-1', email: 'root@example.com'), 'oidc');

        $this->get('/api/auth/oauth/oidc/callback')
            ->assertRedirect(linkRequiredRedirect('oidc', 'root@example.com'));

        $this->assertGuest();
        $this->getJson('/api/admin/tokens')->assertUnauthorized();
        $this->assertDatabaseCount('oauth_connections', 0);

        expect(session(PendingOAuthLink::SESSION_KEY))->toMatchArray([
            'user_id' => $root->id,
            'provider' => 'oidc',
            'provider_id' => 'attacker-1',
        ]);
    });

    it('is linked once the account signs in with its password and authenticator code', function (): void {
        enableProvider();
        [$user, $secret] = userWithAuthenticator(['email' => 'jane@example.com']);

        fakeSocialiteCallback(socialiteUser(email: 'jane@example.com'));

        $this->get('/api/auth/oauth/google/callback')
            ->assertRedirect(linkRequiredRedirect('google', 'jane@example.com'));

        $this->postJson('/api/auth/login', ['email' => 'jane@example.com', 'password' => 'password'])
            ->assertExactJson(['two_factor' => true]);

        // The password alone links nothing.
        $this->assertGuest();
        $this->assertDatabaseCount('oauth_connections', 0);

        $this->postJson('/api/auth/authenticator/verify-challenge', [
            'code' => (new Google2FA)->getCurrentOtp($secret),
        ])->assertSuccessful();

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('oauth_connections', [
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_id' => '1001',
        ]);
        expect(session()->has(PendingOAuthLink::SESSION_KEY))->toBeFalse()
            ->and(AuditLog::query()->forEvent(AuditEvent::ACCOUNT_OAUTH_CONNECTION_CREATED)->sole()->properties)
            ->toMatchArray(['provider' => 'google', 'method' => 'sign-in']);

        // From now on the identity stands in for the password.
        auth()->logout();
        $this->get('/api/auth/oauth/google/callback')->assertRedirect('/auth/login/authenticator');
        $this->assertGuest();
    });

    it('is linked by a password sign-in on an account with no second factor', function (): void {
        enableProvider();
        $user = User::factory()->create(['email' => 'jane@example.com']);

        fakeSocialiteCallback(socialiteUser(email: 'jane@example.com'));

        $this->get('/api/auth/oauth/google/callback');

        $this->postJson('/api/auth/login', ['email' => 'jane@example.com', 'password' => 'password'])
            ->assertSuccessful();

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('oauth_connections', ['user_id' => $user->id, 'provider_id' => '1001']);
    });

    it('is linked by a passkey sign-in', function (): void {
        enableProvider();
        $user = User::factory()->create(['email' => 'jane@example.com']);
        $passkey = secondFactorPasskey($user);

        fakeSocialiteCallback(socialiteUser(email: 'jane@example.com'));
        $this->mock(FindPasskeyToAuthenticateAction::class)
            ->shouldReceive('execute')
            ->andReturn($passkey);

        $this->get('/api/auth/oauth/google/callback');

        $this->withSession(['passkeys.authentication-options' => '{}'])
            ->postJson('/api/auth/passkeys/verify-authentication', ['id' => 'credential'])
            ->assertNoContent();

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('oauth_connections', ['user_id' => $user->id, 'provider_id' => '1001']);
    });

    it('is linked by a passkey answering the second-factor challenge', function (): void {
        enableProvider();
        $user = User::factory()->create(['email' => 'jane@example.com']);
        $passkey = secondFactorPasskey($user);

        fakeSocialiteCallback(socialiteUser(email: 'jane@example.com'));
        $this->mock(FindPasskeyToAuthenticateAction::class)
            ->shouldReceive('execute')
            ->andReturn($passkey);

        $this->get('/api/auth/oauth/google/callback');

        $this->postJson('/api/auth/login', ['email' => 'jane@example.com', 'password' => 'password'])
            ->assertExactJson(['two_factor' => true]);
        $this->assertDatabaseCount('oauth_connections', 0);

        $this->withSession(['passkeys.second-factor-options' => '{}'])
            ->postJson('/api/auth/second-factor/verify-passkey', ['id' => 'credential'])
            ->assertNoContent();

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('oauth_connections', ['user_id' => $user->id, 'provider_id' => '1001']);
    });

    it('is dropped, not linked, by a sign-in to another account', function (): void {
        enableProvider();
        $jane = User::factory()->create(['email' => 'jane@example.com']);
        $bob = User::factory()->create(['email' => 'bob@example.com']);

        fakeSocialiteCallback(socialiteUser(email: 'jane@example.com'));

        $this->get('/api/auth/oauth/google/callback');

        $this->postJson('/api/auth/login', ['email' => 'bob@example.com', 'password' => 'password'])
            ->assertSuccessful();

        $this->assertAuthenticatedAs($bob);
        $this->assertDatabaseCount('oauth_connections', 0);
        expect(session()->has(PendingOAuthLink::SESSION_KEY))->toBeFalse();

        // Signing in to the matched account afterwards doesn't pick it back up.
        auth()->logout();
        $this->postJson('/api/auth/login', ['email' => 'jane@example.com', 'password' => 'password'])
            ->assertSuccessful();
        $this->assertAuthenticatedAs($jane);
        $this->assertDatabaseCount('oauth_connections', 0);
    });

    it('waits 10 minutes for the sign-in', function (): void {
        enableProvider();
        $user = User::factory()->create(['email' => 'jane@example.com']);

        fakeSocialiteCallback(socialiteUser(email: 'jane@example.com'));

        $this->get('/api/auth/oauth/google/callback');

        $this->travel(PendingOAuthLink::LIFETIME + 1)->seconds();

        $this->postJson('/api/auth/login', ['email' => 'jane@example.com', 'password' => 'password'])
            ->assertSuccessful();

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('oauth_connections', 0);
    });

    it('is dropped by a sign-in through an identity that is already linked', function (): void {
        enableProvider();
        enableProvider('github');
        $user = User::factory()->create(['email' => 'jane@example.com']);
        $user->oauthConnections()->create(['provider' => 'github', 'provider_id' => '3003']);

        fakeSocialiteCallback(socialiteUser(email: 'jane@example.com'));
        fakeSocialiteCallback(socialiteUser(id: '3003', email: 'jane@example.com'), 'github');

        $this->get('/api/auth/oauth/google/callback');
        $this->get('/api/auth/oauth/github/callback')->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseMissing('oauth_connections', ['provider' => 'google']);
        expect(session()->has(PendingOAuthLink::SESSION_KEY))->toBeFalse();
    });

    it('keeps the path the sign-in started from', function (): void {
        enableProvider();
        User::factory()->create(['email' => 'jane@example.com']);

        fakeSocialiteCallback(socialiteUser(email: 'jane@example.com'));

        $this->get('/api/auth/oauth/google/redirect?intended=/servers');

        $this->get('/api/auth/oauth/google/callback')->assertRedirect(
            '/auth/login?'.http_build_query(['oauth_link' => 'google', 'email' => 'jane@example.com', 'redirect' => '/servers']),
        );
    });

    it('asks for the sign-in rather than failing when registration is on', function (): void {
        enableProvider();
        oauthSettings(['registration' => true]);
        User::factory()->create(['email' => 'jane@example.com']);

        fakeSocialiteCallback(socialiteUser(email: 'jane@example.com'));

        $this->get('/api/auth/oauth/google/callback')
            ->assertRedirect(linkRequiredRedirect('google', 'jane@example.com'));
        $this->assertDatabaseCount('users', 1);
    });

    it('turns a suspended account away', function (): void {
        enableProvider();
        User::factory()->create(['email' => 'jane@example.com', 'suspended_at' => now()]);

        fakeSocialiteCallback(socialiteUser(email: 'jane@example.com'));

        $this->get('/api/auth/oauth/google/callback')
            ->assertRedirect('/auth/login?oauth_error=account_suspended');
        expect(session()->has(PendingOAuthLink::SESSION_KEY))->toBeFalse();
    });
});

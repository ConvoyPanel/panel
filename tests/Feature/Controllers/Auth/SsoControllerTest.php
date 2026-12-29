<?php

use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/** Build a signed SSO deep link for the given user, mirroring Admin\UserController::getSSOToken. */
function ssoLink(User $user, ?string $nonce = null, string $expires = '+60 seconds', ?string $redirect = null): string
{
    return URL::temporarySignedRoute('auth.sso.consume', new DateTimeImmutable($expires), array_filter([
        'uuid' => $user->uuid,
        'nonce' => $nonce ?? Str::random(40),
        'redirect' => $redirect,
    ]));
}

it('logs the target user in when a valid signed link is consumed', function (): void {
    $user = User::factory()->create();

    $this->get(ssoLink($user))
        ->assertRedirect(route('index'));

    $this->assertAuthenticatedAs($user);
});

it('opens the page the link was made for', function (): void {
    $user = User::factory()->create();

    $this->get(ssoLink($user, redirect: '/servers/1a2b3c4d?tab=backups'))
        ->assertRedirect(url('/servers/1a2b3c4d?tab=backups'));

    $this->assertAuthenticatedAs($user);
});

it('says on the sign-in page why a link did not work', function (Closure $link, array $query): void {
    $user = User::factory()->create();

    $this->get($link($user))->assertRedirect(url('/auth/login?'.http_build_query($query)));
    $this->assertGuest();
})->with([
    'another page than it was signed for' => [
        fn (User $user) => str_replace('servers', 'admin', ssoLink($user, redirect: '/servers')),
        ['link_error' => 'link_invalid'],
    ],
    'a changed signature' => [
        fn (User $user) => ($link = ssoLink($user)) && $link[-1] === 'a' ? substr($link, 0, -1).'b' : substr($link, 0, -1).'a',
        ['link_error' => 'link_invalid'],
    ],
    'expired' => [
        fn (User $user) => ssoLink($user, expires: '-1 second', redirect: '/servers/1a2b3c4d'),
        ['link_error' => 'link_expired', 'redirect' => '/servers/1a2b3c4d'],
    ],
    'an unknown user' => [
        fn () => ssoLink(User::factory()->make(['uuid' => Str::uuid()->toString()])),
        ['link_error' => 'link_invalid'],
    ],
    'a suspended user' => [
        function (User $user) {
            $user->forceFill(['suspended_at' => now()])->save();

            return ssoLink($user);
        },
        ['link_error' => 'account_suspended'],
    ],
]);

it('works once', function (): void {
    $user = User::factory()->create();
    $link = ssoLink($user, redirect: '/servers/1a2b3c4d');

    // First use logs in; log back out so the second use is judged on the nonce alone.
    $this->get($link)->assertRedirect(url('/servers/1a2b3c4d'));
    $this->post('/api/auth/logout');

    $this->get($link)->assertRedirect(url('/auth/login?'.http_build_query([
        'link_error' => 'link_used', 'redirect' => '/servers/1a2b3c4d',
    ])));
    $this->assertGuest();
});

it('opens its page again in the browser it signed in', function (): void {
    $user = User::factory()->create();
    $link = ssoLink($user, redirect: '/servers/1a2b3c4d');

    $this->get($link);
    $this->get($link)->assertRedirect(url('/servers/1a2b3c4d'));

    // It signs nobody else in.
    $this->actingAs(User::factory()->create())->get($link)
        ->assertRedirect(url('/auth/login?'.http_build_query(['link_error' => 'link_used', 'redirect' => '/servers/1a2b3c4d'])));
});

it('replaces the session of whoever is already signed in', function (): void {
    $admin = User::factory()->create();
    $user = User::factory()->create();

    $this->actingAs($admin)
        ->get(ssoLink($user))
        ->assertRedirect(route('index'));

    $this->assertAuthenticatedAs($user);
});

describe('making a link', function (): void {
    beforeEach(function (): void {
        $this->user = User::factory()->create();
        $this->withToken(app(CreateApplicationTokenService::class)->handle(null, 'billing')->plainTextToken);
    });

    it('takes the page to open', function (): void {
        $link = $this->postJson("/api/application/v1/users/{$this->user->id}/generate-sso-token", ['redirect' => '/servers/1a2b3c4d'])
            ->assertCreated()
            ->assertJsonPath('data.user_id', $this->user->id)
            ->json('data.link');

        // A browser, not the token that made the link.
        Auth::shouldUse('web');
        $this->flushHeaders()->get($link)->assertRedirect(url('/servers/1a2b3c4d'));
    });

    it('refuses another site', function (string $page): void {
        $this->postJson("/api/application/v1/users/{$this->user->id}/generate-sso-token", ['redirect' => $page])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('redirect');
    })->with(['https://evil.test', '//evil.test', '/\\evil.test', 'servers', "/\t/evil.test", 'javascript:alert(1)']);

    it('makes a new one for a repeated idempotency key, since each works once', function (): void {
        $make = fn () => $this->postJson("/api/application/v1/users/{$this->user->id}/generate-sso-token", [], ['Idempotency-Key' => 'login-1'])
            ->assertCreated()
            ->json('data.link');

        expect($make())->not->toBe($make());
    });
});

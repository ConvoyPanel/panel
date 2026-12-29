<?php

use App\Actions\Auth\StorePasskeyAction;
use App\Data\User\PasskeyData;
use App\Models\User;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;

it('challenges a password login when the account has a passkey', function (): void {
    $user = User::factory()->create();
    secondFactorPasskey($user);

    $this->postJson('/api/auth/login', [
        'email' => $user->email,
        'password' => 'password',
    ])
        ->assertSuccessful()
        ->assertExactJson(['two_factor' => true])
        ->assertSessionHas('login.id', $user->id);

    $this->assertGuest();
});

it('logs a password-only account in without a challenge', function (): void {
    $user = User::factory()->create();

    $this->postJson('/api/auth/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertSuccessful();

    $this->assertAuthenticatedAs($user);
});

it('reports the methods belonging to the pending login', function (): void {
    $user = User::factory()->create();
    secondFactorPasskey($user);
    $user->forceFill([
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['one-code'])),
    ])->save();

    $this->withSession(['login.id' => $user->id])
        ->getJson('/api/auth/second-factor')
        ->assertExactJson([
            'authenticator' => false,
            'passkey' => true,
            'recovery' => true,
            'old_passkey_address' => null,
        ]);
});

it('names the old address of passkeys the panel has moved away from', function (): void {
    $user = User::factory()->create();
    config(['passkeys.relying_party.id' => 'cloud.example.org']);
    $passkey = secondFactorPasskey($user);
    config(['passkeys.relying_party.id' => 'panel.example.com']);

    // It still counts as the second step.
    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
        ->assertExactJson(['two_factor' => true]);
    $this->getJson('/api/auth/second-factor')
        ->assertJsonPath('passkey', false)
        ->assertJsonPath('old_passkey_address', 'cloud.example.org');
    // The browser wouldn't find it, so it isn't asked.
    $this->getJson('/api/auth/second-factor/passkey-options')->assertUnprocessable();

    expect(PasskeyData::from($passkey)->formerAddress)->toBe('cloud.example.org');

    // One for the new address is enough again.
    $new = secondFactorPasskey($user);
    $this->getJson('/api/auth/second-factor')
        ->assertJsonPath('passkey', true)
        ->assertJsonPath('old_passkey_address', null);
    expect(PasskeyData::from($new)->formerAddress)->toBeNull();
});

it('takes the address of a passkey that just worked', function (): void {
    config(['passkeys.relying_party.id' => 'cloud.example.org']);
    $passkey = secondFactorPasskey(User::factory()->create());
    config(['passkeys.relying_party.id' => 'panel.example.com']);

    $passkey->update(['name' => 'Renamed']);
    expect($passkey->formerAddress())->toBe('cloud.example.org');

    $passkey->update(['last_used_at' => now()]);
    expect($passkey->formerAddress())->toBeNull();
});

it('logs in only when the asserted passkey belongs to the pending user', function (): void {
    $user = User::factory()->create();
    $passkey = secondFactorPasskey($user);

    $this->mock(FindPasskeyToAuthenticateAction::class)
        ->shouldReceive('execute')
        ->once()
        ->andReturn($passkey);

    $this->withSession([
        'login.id' => $user->id,
        'login.remember' => false,
        'passkeys.second-factor-options' => '{}',
    ])->postJson('/api/auth/second-factor/verify-passkey', ['id' => 'credential'])
        ->assertNoContent()
        ->assertSessionMissing('login.id');

    $this->assertAuthenticatedAs($user);
});

it('rejects a valid passkey belonging to another account', function (): void {
    $pendingUser = User::factory()->create();
    $otherPasskey = secondFactorPasskey(User::factory()->create());

    $this->mock(FindPasskeyToAuthenticateAction::class)
        ->shouldReceive('execute')
        ->once()
        ->andReturn($otherPasskey);

    $this->withSession([
        'login.id' => $pendingUser->id,
        'passkeys.second-factor-options' => '{}',
    ])->postJson('/api/auth/second-factor/verify-passkey', ['id' => 'credential'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_passkey');

    $this->assertGuest();
});

/**
 * A passkey-only account now reaches the TOTP challenge (a password login is
 * challenged on either factor), but has no `two_factor_secret`. Fortify's
 * request decrypts that column whenever a `code` is present, so this posted
 * straight through a DecryptException and 500'd before the guard existed.
 */
it('rejects a code on the authenticator challenge for a passkey-only account', function (): void {
    $user = User::factory()->create();
    secondFactorPasskey($user);
    $user->forceFill([
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['recovery-code'])),
    ])->save();

    $this->withSession(['login.id' => $user->id])
        ->postJson('/api/auth/authenticator/verify-challenge', ['code' => '123456'])
        ->assertStatus(422);

    $this->assertGuest();
});

it('still accepts a recovery code on the challenge for a passkey-only account', function (): void {
    $user = User::factory()->create();
    secondFactorPasskey($user);
    $user->forceFill([
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['recovery-code'])),
    ])->save();

    $this->withSession(['login.id' => $user->id])
        ->postJson('/api/auth/authenticator/verify-challenge', ['recovery_code' => 'recovery-code'])
        ->assertSuccessful();

    $this->assertAuthenticatedAs($user);
});

it('issues recovery codes with the first passkey', function (): void {
    $user = User::factory()->create();
    $passkey = secondFactorPasskey($user);

    $this->mock(StorePasskeyAction::class)
        ->shouldReceive('execute')
        ->once()
        ->andReturn($passkey);

    $response = $this->actingAs($user)
        ->withSession(confirmedSession() + [
            'passkeys.registration-options' => '{}',
        ])
        ->postJson('/api/client/v1/account/passkeys/verify-registration', ['id' => 'credential'])
        ->assertSuccessful()
        ->assertJsonCount(8, 'meta.recovery_codes');

    expect($response->json('meta.recovery_codes'))->each->toBeString()
        ->and($user->fresh()->two_factor_recovery_codes)->not->toBeNull();
});

/** The code an authenticator app shows `$steps` half-minutes from now. */
function authenticatorCode(string $secret, int $steps = 0): string
{
    $engine = app(Google2FA::class);

    return $engine->oathTotp($secret, $engine->getTimestamp() + $steps);
}

it('accepts authenticator codes one step either side and no further', function (int $steps, bool $accepted): void {
    $codes = app(TwoFactorAuthenticationProvider::class);
    $secret = $codes->generateSecretKey();

    // The step may turn over between making the code and checking it, so an edge case gets a retry
    // from the new step.
    $before = app(Google2FA::class)->getTimestamp();
    $result = $codes->verify($secret, authenticatorCode($secret, $steps));
    if (app(Google2FA::class)->getTimestamp() !== $before) {
        $secret = $codes->generateSecretKey();
        $result = $codes->verify($secret, authenticatorCode($secret, $steps));
    }

    expect($result)->toBe($accepted);
})->with([
    'two steps old' => [-2, false],
    'one step old' => [-1, true],
    'current' => [0, true],
    'one step early' => [1, true],
    'two steps early' => [2, false],
    'ten minutes old' => [-20, false],
]);

it('accepts an authenticator code once for as long as it could be valid', function (): void {
    $codes = app(TwoFactorAuthenticationProvider::class);
    $secret = $codes->generateSecretKey();
    $code = authenticatorCode($secret, 1);

    expect($codes->verify($secret, $code))->toBeTrue()
        ->and($codes->verify($secret, $code))->toBeFalse();

    // Fortify forgot a code after a minute, while one used early is good for a minute and a half.
    // Only the cache follows the test clock, so the code itself is still valid here.
    $this->travel(85)->seconds();
    expect($codes->verify($secret, $code))->toBeFalse();
});

it('answers a malformed sign-in with a validation error', function (): void {
    $this->postJson('/api/auth/login', ['email' => ['a' => 1], 'password' => 'x'])->assertUnprocessable();
});

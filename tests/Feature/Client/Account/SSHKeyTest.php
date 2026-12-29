<?php

use App\Models\SSHKey;
use App\Models\User;

// A real, well-formed ed25519 public key (algorithm name echoed inside the base64 blob).
const VALID_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAINZ0iyF9j8kT1Z7Xwq9pT5Q4tqUeq0m5Yy8VqQ2Jb3n user@example';

it('adds a key to the keychain', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->postJson('/api/client/v1/account/ssh-keys', [
            'name' => 'laptop',
            'public_key' => VALID_KEY,
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.name', 'laptop');

    expect($user->sshKeys()->count())->toBe(1);
});

it('rejects a malformed public key', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->postJson('/api/client/v1/account/ssh-keys', [
            'name' => 'bad',
            'public_key' => 'ssh-ed25519 not-base64!!!',
        ])
        ->assertJsonValidationErrors('public_key');
});

it('rejects a key whose embedded algorithm is mismatched', function (): void {
    $user = User::factory()->create();

    // Valid base64 but the blob declares ssh-ed25519, not ssh-rsa.
    $body = explode(' ', VALID_KEY)[1];

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->postJson('/api/client/v1/account/ssh-keys', [
            'name' => 'spoofed',
            'public_key' => "ssh-rsa {$body}",
        ])
        ->assertJsonValidationErrors('public_key');
});

it('lists only the current user\'s keys', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $user->sshKeys()->create(['name' => 'mine', 'public_key' => VALID_KEY]);
    $other->sshKeys()->create(['name' => 'theirs', 'public_key' => VALID_KEY]);

    $this->actingAs($user)
        ->getJson('/api/client/v1/account/ssh-keys')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'mine');
});

it('only lets a user delete their own key', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $victim = $other->sshKeys()->create(['name' => 'victim', 'public_key' => VALID_KEY]);

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->deleteJson("/api/client/v1/account/ssh-keys/{$victim->id}")
        ->assertNotFound();

    expect(SSHKey::query()->whereKey($victim->id)->exists())->toBeTrue();
});

it('deletes the user\'s own key', function (): void {
    $user = User::factory()->create();
    $key = $user->sshKeys()->create(['name' => 'temp', 'public_key' => VALID_KEY]);

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->deleteJson("/api/client/v1/account/ssh-keys/{$key->id}")
        ->assertNoContent();

    expect(SSHKey::query()->whereKey($key->id)->exists())->toBeFalse();
});

/**
 * An SSH key grants server access and outlives the session that added it, so a
 * live session alone must not be enough — same rule as API tokens and passkeys.
 */
it('refuses to add a key without a confirmed identity', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/api/client/v1/account/ssh-keys', [
            'name' => 'unconfirmed',
            'public_key' => VALID_KEY,
        ])
        ->assertForbidden();

    expect($user->sshKeys()->count())->toBe(0);
});

it('adds a 4096-bit RSA key and refuses a second line', function (): void {
    $user = User::factory()->create();
    $field = fn (string $bytes) => pack('N', strlen($bytes)).$bytes;
    $rsa = 'ssh-rsa '.base64_encode($field('ssh-rsa').$field("\1\0\1").$field("\0".str_repeat("\xc5", 512))).' user@example';
    $add = fn (string $key) => $this->actingAs($user)
        ->withSession(confirmedSession())
        ->postJson('/api/client/v1/account/ssh-keys', ['name' => 'laptop', 'public_key' => $key]);

    expect(strlen($rsa))->toBeGreaterThan(700);
    $add($rsa."\n")->assertSuccessful();
    $add($rsa."\n".VALID_KEY)->assertJsonValidationErrors(['public_key' => 'single key on one line']);

    expect($user->sshKeys()->count())->toBe(1);
});

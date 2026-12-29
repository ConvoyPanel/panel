<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

/*
 * Postgres compares text case-sensitively, so emails are stored lowercase and every address that
 * comes in is lowercased before it is looked up or checked for uniqueness.
 */

it('stores an email lowercase', function (): void {
    $user = User::factory()->create(['email' => ' Ada@Example.COM ']);

    expect($user->fresh()->email)->toBe('ada@example.com');
});

it('signs in with the email typed in any case', function (): void {
    User::factory()->create(['email' => 'ada@example.com', 'password' => 'password']);

    $this->postJson('/api/auth/login', ['email' => 'Ada@Example.com', 'password' => 'password'])
        ->assertOk();

    $this->assertAuthenticated();
});

it('refuses a second account for the same address in another case', function (): void {
    Http::fake(['https://api.pwnedpasswords.com/*' => Http::response('', 200)]);
    User::factory()->create(['email' => 'wren@example.com']);

    $this->actingAs(admin())->postJson('/api/admin/users', [
        'name' => 'Wren Alcott',
        'email' => 'Wren@Example.com',
        'is_root_admin' => false,
    ])->assertJsonValidationErrors('email');
});

it('stores an admin-created account\'s email lowercase', function (): void {
    $this->actingAs(admin())->postJson('/api/admin/users', [
        'name' => 'Wren Alcott',
        'email' => 'Wren@Example.com',
        'is_root_admin' => false,
    ])->assertSuccessful()->assertJsonPath('data.email', 'wren@example.com');
});

it('refuses an admin edit that would give two accounts one address', function (): void {
    User::factory()->create(['email' => 'wren@example.com']);
    $other = User::factory()->create(['email' => 'other@example.com']);

    $this->actingAs(admin())->putJson("/api/admin/users/{$other->id}", [
        'name' => $other->name,
        'email' => 'WREN@example.com',
    ])->assertJsonValidationErrors('email');
});

it('finds a user by email in any case in the admin list', function (): void {
    $user = User::factory()->create(['email' => 'wren@example.com']);

    $this->actingAs(admin())
        ->getJson('/api/admin/users?filter[email]=Wren@Example.com')
        ->assertOk()
        ->assertJsonPath('data.0.id', $user->id);
});

it('refuses changing your email to another account\'s in another case', function (): void {
    User::factory()->create(['email' => 'taken@example.com']);
    $user = User::factory()->create(['email' => 'old@example.com']);

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->patchJson('/api/client/v1/account/email', ['email' => 'Taken@Example.com'])
        ->assertJsonValidationErrors('email');
});

<?php

use App\Models\User;

it('lists only the authenticated user oauth connections', function (): void {
    config(['oauth.providers.google.label' => 'Google']);
    $user = User::factory()->create();
    $user->oauthConnections()->create([
        'provider' => 'google',
        'provider_id' => '1',
        'email' => 'me@example.com',
    ]);

    $other = User::factory()->create();
    $other->oauthConnections()->create(['provider' => 'github', 'provider_id' => '2']);

    $this->actingAs($user)
        ->getJson('/api/client/v1/account/oauth-connections')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.provider', 'google')
        ->assertJsonPath('data.0.label', 'Google')
        ->assertJsonPath('data.0.email', 'me@example.com');
});

it('unlinks a connection the user owns', function (): void {
    $user = User::factory()->create();
    $connection = $user->oauthConnections()->create(['provider' => 'google', 'provider_id' => '1']);

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->deleteJson("/api/client/v1/account/oauth-connections/{$connection->id}")
        ->assertNoContent();

    $this->assertDatabaseMissing('oauth_connections', ['id' => $connection->id]);
});

it('refuses to unlink without a confirmed identity', function (): void {
    $user = User::factory()->create();
    $connection = $user->oauthConnections()->create(['provider' => 'google', 'provider_id' => '1']);

    $this->actingAs($user)
        ->deleteJson("/api/client/v1/account/oauth-connections/{$connection->id}")
        ->assertForbidden();

    $this->actingAs($user)
        ->withSession(['auth.identity_confirmed_at' => now()->subSeconds(301)->timestamp])
        ->deleteJson("/api/client/v1/account/oauth-connections/{$connection->id}")
        ->assertForbidden();

    $this->assertDatabaseHas('oauth_connections', ['id' => $connection->id]);
});

it('404s when unlinking someone else connection', function (): void {
    $owner = User::factory()->create();
    $connection = $owner->oauthConnections()->create(['provider' => 'google', 'provider_id' => '1']);
    $intruder = User::factory()->create();

    $this->actingAs($intruder)
        ->withSession(confirmedSession())
        ->deleteJson("/api/client/v1/account/oauth-connections/{$connection->id}")
        ->assertNotFound();

    $this->assertDatabaseHas('oauth_connections', ['id' => $connection->id]);
});

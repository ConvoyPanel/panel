<?php

use App\Enums\Api\ApiKeyType;
use App\Models\User;

/**
 * The Application API (/api/application/v1, Sanctum Bearer tokens) shares the exact
 * same route definitions as the admin panel (/api/admin, web session). These
 * tests lock in the two guarantees that make that sharing safe.
 */
function applicationToken(bool $admin = true): string
{
    $user = User::factory()->create(['is_root_admin' => $admin]);

    return $user->createToken('test', ApiKeyType::APPLICATION)->plainTextToken;
}

it('lets an application token reach shared admin endpoints', function (): void {
    $token = applicationToken();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/application/v1/isos')
        ->assertOk();
});

it('forbids an application token from managing tokens', function (): void {
    $token = applicationToken();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/application/v1/tokens')
        ->assertForbidden();
});

it('still lets a session admin manage tokens', function (): void {
    $user = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($user)
        ->getJson('/api/admin/tokens')
        ->assertOk();
});

it('rejects a non-admin application token', function (): void {
    $token = applicationToken(admin: false);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/application/v1/isos')
        ->assertForbidden();
});

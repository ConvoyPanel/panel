<?php

use App\Data\User\SessionRecordData;
use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\SessionRecord;
use App\Models\User;
use App\Services\Api\CreateAccountTokenService;
use App\Services\Users\UserDeletionService;
use Illuminate\Support\Str;

function seedSession(User $user, string $sessionId, array $attrs = []): SessionRecord
{
    return SessionRecord::query()->create(array_merge([
        'session_id' => $sessionId,
        'user_id' => $user->id,
        'ip_address' => '203.0.113.7',
        'user_agent' => 'Mozilla/5.0',
        'last_active_at' => now(),
    ], $attrs));
}

/** Make a session id "live" in the store so read-time reconciliation keeps its row. */
function storeSession(string $sessionId): void
{
    app('session')->getHandler()->write($sessionId, 'live');
}

beforeEach(fn () => $this->freezeSecond());

it('records the current web session on an authenticated request', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->getJson('/api/client/v1/user')->assertOk();

    expect(SessionRecord::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('records a session whose requests carry a bearer header', function (): void {
    $user = User::factory()->create();

    $this->withCredentials()
        ->withUnencryptedCookie(config('session.cookie'), 'browser')
        ->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'], ['Authorization' => 'Bearer junk'])
        ->assertSuccessful();

    expect(SessionRecord::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('does not record the throwaway session of a cookieless request with a bearer header', function (): void {
    $user = User::factory()->create();

    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'], ['Authorization' => 'Bearer junk']);

    expect(SessionRecord::query()->count())->toBe(0);
});

it('makes remember-me cookies useless when one session is revoked', function (): void {
    $user = User::factory()->create(['remember_token' => 'stale-remember-token']);
    $record = seedSession($user, 'other-device');

    $this->actingAs($user)->withSession(confirmedSession())
        ->deleteJson("/api/client/v1/account/sessions/{$record->id}")
        ->assertNoContent();

    expect($user->fresh()->remember_token)->not->toBe('stale-remember-token');
});

it('answers a signed-out request with a 401 whatever it accepts', function (string $path): void {
    $this->get($path)->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
})->with(['/api/client/v1/user', '/api/admin/users', '/api/auth/identity', '/api/application/v1/users']);

it('marks the account active on a session request, without touching updated_at', function (): void {
    $user = User::factory()->create(['updated_at' => now()->subWeek()]);

    $this->actingAs($user)->getJson('/api/client/v1/user')->assertOk();

    $user->refresh();

    expect($user->last_active_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($user->updated_at->toDateTimeString())->toBe(now()->subWeek()->toDateTimeString());
});

it('writes the account\'s activity at most once a minute across sessions', function (): void {
    $user = User::factory()->create(['last_active_at' => now()->subSeconds(30)]);
    seedSession($user, 'another-tab', ['last_active_at' => now()->subMinutes(5)]);

    $this->actingAs($user)->getJson('/api/client/v1/user')->assertOk();

    expect($user->refresh()->last_active_at->toDateTimeString())->toBe(now()->subSeconds(30)->toDateTimeString());
});

it('does not mark the account active from a bearer-token request', function (): void {
    $user = User::factory()->create();
    $plain = app(CreateAccountTokenService::class)
        ->handle($user, 'cli', ['servers:read'])->plainTextToken;

    $this->withHeader('Authorization', "Bearer {$plain}")
        ->getJson('/api/client/v1/servers')
        ->assertOk();

    expect($user->refresh()->last_active_at)->toBeNull();
});

it('does not record a bearer-token (sessionless) request', function (): void {
    $user = User::factory()->create();
    $plain = app(CreateAccountTokenService::class)
        ->handle($user, 'cli', ['servers:read'])->plainTextToken;

    $this->withHeader('Authorization', "Bearer {$plain}")
        ->getJson('/api/client/v1/servers')
        ->assertOk();

    expect(SessionRecord::query()->count())->toBe(0);
});

it('lists only the current user\'s sessions', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    seedSession($user, 'sess-mine');
    seedSession($other, 'sess-theirs');
    storeSession('sess-mine'); // keep it live so reconciliation doesn't prune it

    // The current session is recorded *after* the response (middleware runs post-controller), so
    // this first request sees only the seeded row — which must be the user's own, not the other's.
    $this->actingAs($user)
        ->getJson('/api/client/v1/account/sessions')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', SessionRecord::where('session_id', 'sess-mine')->value('id'));

    expect(SessionRecord::query()->where('user_id', $user->id)->pluck('session_id'))
        ->toContain('sess-mine')
        ->not->toContain('sess-theirs');
});

it('prunes rows whose session no longer exists in the store', function (): void {
    $user = User::factory()->create();
    $ghost = seedSession($user, 'evicted-session'); // never written to the store

    $this->actingAs($user)
        ->getJson('/api/client/v1/account/sessions')
        ->assertOk()
        ->assertJsonMissing(['id' => $ghost->id]);

    // The reconciliation also deletes the dead row.
    expect(SessionRecord::query()->whereKey($ghost->id)->exists())->toBeFalse();
});

it('revokes another session', function (): void {
    $user = User::factory()->create();
    $record = seedSession($user, 'other-device');

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->deleteJson("/api/client/v1/account/sessions/{$record->id}")
        ->assertNoContent();

    expect(SessionRecord::query()->whereKey($record->id)->exists())->toBeFalse();
});

it('needs a confirmed identity to revoke a session', function (): void {
    $user = User::factory()->create();
    $record = seedSession($user, 'other-device');
    storeSession('other-device');

    $this->actingAs($user)
        ->deleteJson("/api/client/v1/account/sessions/{$record->id}")
        ->assertForbidden();

    expect(SessionRecord::query()->whereKey($record->id)->exists())->toBeTrue()
        ->and(app('session')->getHandler()->read('other-device'))->not->toBe('');
});

it('only lets a user revoke their own session', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $record = seedSession($other, 'victim-device');

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->deleteJson("/api/client/v1/account/sessions/{$record->id}")
        ->assertNotFound();

    expect(SessionRecord::query()->whereKey($record->id)->exists())->toBeTrue();
});

it('revokes every other session and keeps this one', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $handler = app('session')->getHandler();

    // The request carries this session's cookie, so the row seeded for it is the current one. A
    // JSON request sends cookies only with credentials.
    $currentId = Str::random(40);
    $current = seedSession($user, $currentId);

    foreach (['device-a', 'device-b', 'theirs'] as $sessionId) {
        seedSession($sessionId === 'theirs' ? $other : $user, $sessionId);
        storeSession($sessionId);
    }

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->withCredentials()
        ->withCookie(config('session.cookie'), $currentId)
        ->deleteJson('/api/client/v1/account/sessions')
        ->assertNoContent();

    expect(SessionRecord::query()->where('user_id', $user->id)->pluck('id')->all())->toBe([$current->id])
        ->and($handler->read('device-a'))->toBe('')
        ->and($handler->read('device-b'))->toBe('')
        // Someone else's session is not this account's to revoke.
        ->and($handler->read('theirs'))->not->toBe('')
        ->and(SessionRecord::query()->where('user_id', $other->id)->count())->toBe(1)
        ->and($this->app['auth']->guard('web')->check())->toBeTrue();
});

it('cycles the remember token when revoking the other sessions', function (): void {
    $user = User::factory()->create([
        'remember_token' => 'stale-remember-token',
        'updated_at' => now()->subWeek(),
    ]);

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->deleteJson('/api/client/v1/account/sessions')
        ->assertNoContent();

    // A remember-me cookie signs a device back in on its own, so the revocation would otherwise
    // last only until the evicted device's next request.
    $user->refresh();

    expect($user->remember_token)->not->toBe('stale-remember-token')
        ->and($user->updated_at->toDateTimeString())->toBe(now()->subWeek()->toDateTimeString());
});

it('needs a confirmed identity to revoke the other sessions', function (): void {
    $user = User::factory()->create(['remember_token' => 'stale-remember-token']);
    $record = seedSession($user, 'device-a');

    $this->actingAs($user)->deleteJson('/api/client/v1/account/sessions')->assertForbidden();

    expect(SessionRecord::query()->whereKey($record->id)->exists())->toBeTrue()
        ->and($user->refresh()->remember_token)->toBe('stale-remember-token');
});

it('records how many sessions it revoked', function (): void {
    $user = User::factory()->create();
    seedSession($user, 'device-a');
    seedSession($user, 'device-b');

    $this->actingAs($user)
        ->withSession(confirmedSession())
        ->deleteJson('/api/client/v1/account/sessions')
        ->assertNoContent();

    expect(AuditLog::query()->forEvent(AuditEvent::ACCOUNT_OTHER_SESSIONS_REVOKED)->sole()->properties->all())
        ->toBe(['count' => 2]);
});

it('destroys a user\'s store sessions and rows through the user deletion service', function (): void {
    $user = User::factory()->create();
    seedSession($user, 'device-a');
    storeSession('device-a');

    $handler = app('session')->getHandler();
    expect($handler->read('device-a'))->not->toBe(''); // live before

    app(UserDeletionService::class)->delete($user);

    expect($handler->read('device-a'))->toBe('') // Redis session destroyed
        ->and(SessionRecord::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('marks the requesting session as current', function (): void {
    $user = User::factory()->create();
    $record = seedSession($user, 'abc123');

    expect(SessionRecordData::fromModel($record, 'abc123')->isCurrent)->toBeTrue()
        ->and(SessionRecordData::fromModel($record, 'different')->isCurrent)->toBeFalse();
});

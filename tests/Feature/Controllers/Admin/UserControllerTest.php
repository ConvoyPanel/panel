<?php

use App\Enums\Api\ApiKeyType;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerLifecycle;
use App\Facades\Audit;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\Server;
use App\Models\SessionRecord;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

it('revokes API tokens when an admin is demoted', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create(['is_root_admin' => true]);
    $target->createToken('test', ApiKeyType::ACCOUNT);

    expect($target->tokens()->count())->toBe(1);

    $response = $this->actingAs($admin)->putJson("/api/admin/users/{$target->id}", [
        'name' => $target->name,
        'email' => $target->email,
        'is_root_admin' => false,
    ]);

    $response->assertOk();
    expect($target->fresh()->tokens()->count())->toBe(0);
});

it('keeps API tokens when an update does not demote the user', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create(['is_root_admin' => true]);
    $target->createToken('test', ApiKeyType::ACCOUNT);

    $this->actingAs($admin)->putJson("/api/admin/users/{$target->id}", [
        'name' => 'Renamed',
        'email' => $target->email,
        'is_root_admin' => true,
    ])->assertOk();

    expect($target->fresh()->tokens()->count())->toBe(1);
});

it('deletes users through the deletion service cleanup path', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create();
    $target->createToken('test', ApiKeyType::ACCOUNT);

    SessionRecord::query()->create([
        'session_id' => 'target-device',
        'user_id' => $target->id,
        'ip_address' => '203.0.113.7',
        'user_agent' => 'Mozilla/5.0',
        'last_active_at' => now(),
    ]);

    $handler = app('session')->getHandler();
    $handler->write('target-device', 'live');

    $this->actingAs($admin)
        ->deleteJson("/api/admin/users/{$target->id}")
        ->assertNoContent();

    expect(User::query()->whereKey($target->id)->exists())->toBeFalse()
        ->and($target->tokens()->count())->toBe(0)
        ->and(SessionRecord::query()->where('user_id', $target->id)->exists())->toBeFalse()
        ->and($handler->read('target-device'))->toBe('');
});

it('mints a single-use signed SSO link for a user', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create();

    $response = $this->actingAs($admin)
        ->postJson("/api/admin/users/{$target->id}/generate-sso-token")
        ->assertSuccessful();

    $response->assertJsonPath('data.user_id', $target->id);
    $link = $response->json('data.link');
    expect($link)->toContain('/api/auth/sso/'.$target->uuid)
        ->and($link)->toContain('signature=');

    // The freshly minted link is honored by the consume endpoint (logs the target in). Drop the
    // admin session first so the `guest`-only consume route runs (a fresh browser has no session).
    auth()->logout();

    $this->get($link)->assertRedirect(route('index'));
    $this->assertAuthenticatedAs($target);
});

/** A passphrase: no uppercase, digits or symbols, and stronger than anything that has them. */
const ADMIN_SET_PASSPHRASE = 'meandering copper thistle vault';

/**
 * Default the breach check to "not found", i.e. not breached. Registered at call time so a fake a
 * test set up beforehand is matched first and wins (Http::fake is first-match-wins). Without it the
 * suite-wide preventStrayRequests() would throw, `uncompromised()` would swallow that and fail
 * open, and these would pass because the check *errored* rather than because it succeeded.
 */
function allowBreachCheck(): void
{
    Http::fake(['https://api.pwnedpasswords.com/*' => Http::response('', 200)]);
}

it('creates a user under the panel password policy', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    allowBreachCheck();

    $response = $this->actingAs($admin)->postJson('/api/admin/users', [
        'name' => 'Wren Alcott',
        'email' => 'wren@example.com',
        'password' => ADMIN_SET_PASSPHRASE,
        'is_root_admin' => false,
    ])->assertSuccessful();

    $response->assertJsonPath('data.email', 'wren@example.com')
        ->assertJsonPath('data.is_root_admin', false)
        ->assertJsonPath('data.servers_count', 0);

    $created = User::query()->where('email', 'wren@example.com')->sole();
    expect(Hash::check(ADMIN_SET_PASSPHRASE, $created->password))->toBeTrue();
});

it('holds an admin-set password to the same policy as a self-chosen one', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    allowBreachCheck();

    // Eight characters cleared Laravel's `Password::defaults()`, which is what these endpoints
    // used to run on while the account screen required twelve.
    $this->actingAs($admin)->postJson('/api/admin/users', [
        'name' => 'Wren Alcott',
        'email' => 'wren@example.com',
        'password' => 'Sh0rt!pw',
        'is_root_admin' => false,
    ])->assertJsonValidationErrors('password');

    // bcrypt hashes at most 72 bytes and ignores the rest, so a longer one would be accepted while
    // only its leading 72 bytes ever authenticated.
    $this->actingAs($admin)->postJson('/api/admin/users', [
        'name' => 'Wren Alcott',
        'email' => 'wren@example.com',
        'password' => str_repeat('a', 73),
        'is_root_admin' => false,
    ])->assertJsonValidationErrors('password');

    expect(User::query()->where('email', 'wren@example.com')->exists())->toBeFalse();
});

it('leaves the password alone when the field is left blank', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create(['password' => Hash::make('Password123!')]);
    $before = $target->password;

    // What the edit form posts for a password the admin never touched.
    $this->actingAs($admin)->putJson("/api/admin/users/{$target->id}", [
        'name' => 'Renamed',
        'email' => $target->email,
        'is_root_admin' => false,
        'password' => '',
    ])->assertOk();

    expect($target->fresh()->password)->toBe($before);
});

it('resets another account password when one is supplied', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create(['password' => Hash::make('Password123!')]);
    allowBreachCheck();

    $this->actingAs($admin)->putJson("/api/admin/users/{$target->id}", [
        'name' => $target->name,
        'email' => $target->email,
        'is_root_admin' => false,
        'password' => ADMIN_SET_PASSPHRASE,
    ])->assertOk();

    expect(Hash::check(ADMIN_SET_PASSPHRASE, $target->fresh()->password))->toBeTrue();
});

it('signs the account out everywhere when an admin resets its password', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create(['remember_token' => 'old-token']);
    $target->createToken('cli', ApiKeyType::ACCOUNT);
    allowBreachCheck();

    SessionRecord::query()->create([
        'session_id' => 'target-device',
        'user_id' => $target->id,
        'ip_address' => '203.0.113.7',
        'user_agent' => 'Mozilla/5.0',
        'last_active_at' => now(),
    ]);
    $handler = app('session')->getHandler();
    $handler->write('target-device', 'live');

    $this->actingAs($admin)->putJson("/api/admin/users/{$target->id}", [
        'name' => $target->name,
        'email' => $target->email,
        'is_root_admin' => false,
        'password' => ADMIN_SET_PASSPHRASE,
    ])->assertOk();

    expect(SessionRecord::query()->where('user_id', $target->id)->exists())->toBeFalse()
        ->and($handler->read('target-device'))->toBe('')
        ->and($target->fresh()->remember_token)->not->toBe('old-token')
        ->and($target->apiKeys()->count())->toBe(0);
});

it('keeps the API keys of an admin changing their own password', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $admin->createToken('cli', ApiKeyType::ACCOUNT);
    allowBreachCheck();

    $this->actingAs($admin)->putJson("/api/admin/users/{$admin->id}", [
        'name' => $admin->name,
        'email' => $admin->email,
        'password' => ADMIN_SET_PASSPHRASE,
    ])->assertOk();

    expect($admin->apiKeys()->count())->toBe(1);
});

it('leaves sessions alone when an update does not touch the password', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create();

    SessionRecord::query()->create([
        'session_id' => 'target-device',
        'user_id' => $target->id,
        'ip_address' => '203.0.113.7',
        'user_agent' => 'Mozilla/5.0',
        'last_active_at' => now(),
    ]);

    $this->actingAs($admin)->putJson("/api/admin/users/{$target->id}", [
        'name' => 'Renamed',
        'email' => $target->email,
        'is_root_admin' => false,
    ])->assertOk();

    expect(SessionRecord::query()->where('user_id', $target->id)->exists())->toBeTrue();
});

it('refuses to let an admin demote or delete their own account', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);

    // Both are one-way doors: the screen you would undo them from is the one you just lost.
    $this->actingAs($admin)->putJson("/api/admin/users/{$admin->id}", [
        'name' => $admin->name,
        'email' => $admin->email,
        'is_root_admin' => false,
    ])->assertConflict();

    $this->actingAs($admin)->deleteJson("/api/admin/users/{$admin->id}")
        ->assertConflict();

    expect($admin->fresh()->is_root_admin)->toBeTrue()
        ->and(User::query()->whereKey($admin->id)->exists())->toBeTrue();
});

it('searches users by name, email fragment and id', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true, 'name' => 'Operator', 'email' => 'ops@example.com']);
    $target = User::factory()->create(['name' => 'Wren Alcott', 'email' => 'wren@contoso.test']);

    $emails = fn (string $term) => collect(
        $this->actingAs($admin)->getJson('/api/admin/users?filter[*]='.$term)
            ->assertOk()
            ->json('data')
    )->pluck('email')->all();

    // `id` is a bigint, and on Postgres comparing it against a term that is not a number is an
    // error rather than a miss — searching by name used to 500 rather than match.
    expect($emails('Alcott'))->toBe(['wren@contoso.test'])
        ->and($emails('contoso'))->toBe(['wren@contoso.test'])
        ->and($emails((string) $target->id))->toBe(['wren@contoso.test'])
        ->and($emails('nobody'))->toBe([]);
});

it('sorts the list by the columns the admin table offers', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true, 'name' => 'Beatrix']);
    $other = User::factory()->create(['name' => 'Aurelio']);

    // The table sends the column it sorted by, which is named after the response property.
    $names = fn (string $sort) => collect(
        $this->actingAs($admin)->getJson('/api/admin/users?sort='.$sort)->assertOk()->json('data')
    )->pluck('name')->all();

    expect($names('name'))->toBe(['Aurelio', 'Beatrix'])
        ->and($names('-name'))->toBe(['Beatrix', 'Aurelio'])
        ->and($names('servers_count'))->toHaveCount(2)
        ->and($names('created_at'))->toHaveCount(2)
        ->and($names('is_root_admin'))->toHaveCount(2);

    expect($other->fresh())->not->toBeNull();
});

it('reports what the account owns as one aggregate, in bytes', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create();
    $node = Node::factory()->create();

    Server::factory()->for($target)->for($node)->create([
        'cpu' => 4,
        'memory' => 8 * 1024 * 1024 * 1024,
        'disk' => 160 * 1024 * 1024 * 1024,
        'bandwidth_usage' => 300 * 1024 * 1024,
        'bandwidth_limit' => 1024 * 1024 * 1024,
    ]);
    Server::factory()->for($target)->for($node)->create([
        'cpu' => 2,
        'memory' => 2 * 1024 * 1024 * 1024,
        'disk' => 40 * 1024 * 1024 * 1024,
        'bandwidth_usage' => 100 * 1024 * 1024,
        'bandwidth_limit' => 1024 * 1024 * 1024,
        'suspended_at' => now(),
    ]);

    // Somebody else's server, on the same node, must not land in these totals.
    Server::factory()->for($node)->create(['cpu' => 32]);

    $resources = $this->actingAs($admin)
        ->getJson("/api/admin/users/{$target->id}")
        ->assertOk()
        ->json('data.resources');

    expect($resources)->toMatchArray([
        'servers_count' => 2,
        'suspended_count' => 1,
        'nodes_count' => 1,
        'cpu' => 6,
        'memory' => 10 * 1024 * 1024 * 1024,
        'disk' => 200 * 1024 * 1024 * 1024,
        'bandwidth_usage' => 400 * 1024 * 1024,
        'bandwidth_limit' => 2 * 1024 * 1024 * 1024,
    ]);
});

it('reports no bandwidth ceiling once a server is unmetered', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create();

    Server::factory()->for($target)->create(['bandwidth_limit' => 1024 * 1024 * 1024]);
    // -1 is the unmetered sentinel. Summed naively it would take a byte off the total and
    // read as a ceiling the account cannot actually hit.
    Server::factory()->for($target)->create(['bandwidth_limit' => -1]);

    $resources = $this->actingAs($admin)
        ->getJson("/api/admin/users/{$target->id}")
        ->assertOk()
        ->json('data.resources');

    expect($resources['bandwidth_limit'])->toBeNull()
        ->and($resources['servers_count'])->toBe(2);
});

it('counts only servers that were never built as not built', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create();

    foreach (ServerLifecycle::cases() as $lifecycle) {
        Server::factory()->for($target)->create(['lifecycle' => $lifecycle]);
    }

    // Waiting for an operating system, installing, and an installation that failed. The one
    // being deleted is there and was built.
    $this->actingAs($admin)
        ->getJson("/api/admin/users/{$target->id}")
        ->assertOk()
        ->assertJsonPath('data.resources.servers_count', count(ServerLifecycle::cases()))
        ->assertJsonPath('data.resources.unbuilt_count', 3);
});

it('counts the credentials on the account and finds its last sign-in', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create();

    $target->createToken('deploy-bot', ApiKeyType::ACCOUNT);
    $target->createToken('panel integration', ApiKeyType::APPLICATION);
    $target->sshKeys()->create(['name' => 'laptop', 'public_key' => 'ssh-ed25519 AAAA laptop']);

    Audit::record(AuditEvent::AUTH_LOGIN_SUCCEEDED, subject: $target, actor: $target);

    $payload = $this->actingAs($admin)
        ->getJson("/api/admin/users/{$target->id}")
        ->assertOk()
        ->json('data');

    // One account key, not two: the application token belongs to the panel.
    expect($payload['api_keys_count'])->toBe(1)
        ->and($payload['ssh_keys_count'])->toBe(1)
        ->and($payload['passkeys_count'])->toBe(0)
        ->and($payload['two_factor_enabled'])->toBeFalse()
        ->and($payload['last_login_at'])->not->toBeNull();
});

it('does not count an admin\'s "Sign in as" as the customer\'s last sign-in', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create();
    $token = app(CreateApplicationTokenService::class)->handle($admin, 'billing')->plainTextToken;

    $link = fn (string $api) => test()->postJson("/api/{$api}/users/{$target->id}/generate-sso-token")->assertSuccessful()->json('data.link');
    $lastLogin = fn () => test()->actingAs($admin)
        ->getJson("/api/admin/users/{$target->id}")
        ->assertOk()
        ->json('data.last_login_at');

    $this->actingAs($admin);
    $this->get($link('admin'))->assertRedirect(route('index'));

    expect(AuditLog::where('event', AuditEvent::AUTH_LOGIN_SUCCEEDED)->sole()->properties['admin_id'])->toBe($admin->id)
        ->and($lastLogin())->toBeNull();

    // The same link asked for by the billing system is the customer coming from there.
    auth()->forgetGuards();
    $this->flushSession();
    $this->withToken($token);
    $url = $link('application/v1');
    $this->flushHeaders();
    auth()->forgetGuards();
    auth()->shouldUse('web');
    $this->get($url)->assertRedirect(route('index'));

    expect($lastLogin())->not->toBeNull();
});

it('says when the account\'s invite lapses, and null once there is none', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $target = User::factory()->create();

    $show = fn () => $this->actingAs($admin)
        ->getJson("/api/admin/users/{$target->id}")
        ->assertOk()
        ->json('data.invite_expires_at');

    expect($show())->toBeNull();

    $this->actingAs($admin)->postJson("/api/admin/users/{$target->id}/invite")->assertOk();

    expect($show())->not->toBeNull();

    $this->actingAs($admin)->deleteJson("/api/admin/users/{$target->id}/invite")->assertNoContent();

    expect($show())->toBeNull();
});

it('keeps the detail fields off the list and the session payload', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);

    // The same UserData object is the client's own session payload and `createdBy` on an API key.
    // Every detail field is Optional so those responses stay exactly as they were.
    $row = $this->actingAs($admin)->getJson('/api/admin/users')->assertOk()->json('data.0');
    expect($row)->not->toHaveKey('resources')
        ->and($row)->not->toHaveKey('two_factor_enabled')
        ->and($row)->toHaveKey('servers_count');

    $session = $this->actingAs($admin)->getJson('/api/client/v1/user')->assertOk()->json('data');
    expect($session)->not->toHaveKey('two_factor_enabled')
        ->and($session)->not->toHaveKey('last_login_ip')
        ->and($session)->not->toHaveKey('invite_expires_at');
});

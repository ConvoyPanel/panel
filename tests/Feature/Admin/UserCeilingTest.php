<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Api\ApiKeyType;
use App\Models\AdminRole;
use App\Models\OAuthConnection;
use App\Models\Passkey;
use App\Models\SessionRecord;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use App\Support\Api\TokenAbilities;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * A narrower admin's reach over other accounts stops at its own role, and a scoped token's at its
 * abilities (App\Policies\UserPolicy).
 *
 * The shipped Billing role holds `users.manage`, and before the ceiling that was enough to make a
 * Superadmin, or to take one over through its password, its second factor, an invite or an SSO
 * link. A token with `users:write` could do the same.
 */
beforeEach(function (): void {
    Http::fake(['https://api.pwnedpasswords.com/*' => Http::response('', 200)]);
    Notification::fake();

    $this->billing = User::factory()->create([
        'admin_role_id' => AdminRole::query()->where('name', 'Billing')->value('id'),
    ]);
});

/** A Superadmin with an authenticator app, a passkey and one of every other credential. */
function fortifiedRoot(): User
{
    $root = User::factory()->create([
        'is_root_admin' => true,
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-one'])),
        'two_factor_confirmed_at' => now(),
    ]);

    secondFactorPasskey($root);
    $root->sshKeys()->create([
        'name' => 'laptop',
        'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI'.str_repeat('a', 20).' laptop',
    ]);
    $root->createToken('deploy', ApiKeyType::ACCOUNT);
    SessionRecord::query()->create([
        'session_id' => 'root-device',
        'user_id' => $root->id,
        'ip_address' => '203.0.113.7',
        'user_agent' => 'Mozilla/5.0',
        'last_active_at' => now(),
    ]);
    OAuthConnection::query()->create(['user_id' => $root->id, 'provider' => 'github', 'provider_id' => '99']);

    return $root;
}

/**
 * Every write on one account, with its nested ids filled in from that account's credentials.
 *
 * @return list<array{0: string, 1: string}>
 */
function writesOn(User $target, string $prefix = 'api/admin'): array
{
    $ids = [
        'apiKey' => $target->apiKeys()->value('id'),
        'sshKey' => $target->sshKeys()->value('id'),
        'passkey' => $target->passkeys()->value('id'),
        'sessionRecord' => $target->sessionRecords()->value('id'),
        'oauthConnection' => $target->oauthConnections()->value('id'),
    ];

    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => Str::startsWith($route->uri(), "{$prefix}/users/{user}"))
        ->flatMap(fn (RoutingRoute $route) => collect($route->methods())
            ->reject(fn (string $method) => in_array($method, ['GET', 'HEAD'], true))
            ->map(fn (string $method) => [$method, '/'.preg_replace_callback(
                '/\{(\w+)\}/',
                fn (array $match) => $match[1] === 'user' ? $target->id : $ids[$match[1]],
                $route->uri(),
            )]))
        ->values()
        ->all();
}

it('puts the ceiling on every write route under an account', function (): void {
    $missing = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => Str::is(['api/admin/users/{user}*', 'api/application/v1/users/{user}*'], $route->uri()))
        ->reject(fn (RoutingRoute $route) => $route->methods() === ['GET', 'HEAD'])
        ->reject(fn (RoutingRoute $route) => in_array('can:administer,user', $route->gatherMiddleware(), true))
        ->map(fn (RoutingRoute $route) => implode('|', $route->methods()).' '.$route->uri())
        ->values()
        ->all();

    expect($missing)->toBe([]);
});

describe('granting a role', function (): void {
    it('refuses to make a Superadmin, however it is asked', function (array $payload): void {
        $this->actingAs($this->billing)
            ->withSession(confirmedSession())
            ->postJson('/api/admin/users', [
                'name' => 'Escalated',
                'email' => 'escalated@example.test',
                'password' => 'meandering copper thistle vault',
                ...$payload,
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Only a full administrator can assign the Superadmin role.');

        expect(User::query()->where('email', 'escalated@example.test')->exists())->toBeFalse();
    })->with([
        'is_root_admin' => [['is_root_admin' => true]],
        'admin_role_id' => [fn () => ['admin_role_id' => AdminRole::superadmin()->id]],
    ]);

    it('refuses to promote an existing account to Superadmin', function (): void {
        $customer = User::factory()->create();

        $this->actingAs($this->billing)
            ->withSession(confirmedSession())
            ->patchJson("/api/admin/users/{$customer->id}", [
                'name' => $customer->name,
                'email' => $customer->email,
                'is_root_admin' => true,
            ])
            ->assertForbidden();

        expect($customer->fresh()->isAdmin())->toBeFalse();
    });

    it('refuses a role holding a permission the admin lacks', function (): void {
        $wider = operator([AdminPermission::USERS_READ, AdminPermission::TOKENS_MANAGE])->adminRole;
        $customer = User::factory()->create();

        $this->actingAs($this->billing)
            ->withSession(confirmedSession())
            ->patchJson("/api/admin/users/{$customer->id}", [
                'name' => $customer->name,
                'email' => $customer->email,
                'admin_role_id' => $wider->id,
            ])
            ->assertForbidden()
            ->assertJsonPath('message', "The {$wider->name} role has permissions yours doesn't, so you can't assign it.");

        $this->actingAs($this->billing)
            ->withSession(confirmedSession())
            ->postJson('/api/admin/users', [
                'name' => 'Accomplice',
                'email' => 'accomplice@example.test',
                'admin_role_id' => $wider->id,
            ])
            ->assertForbidden();

        expect($customer->fresh()->isAdmin())->toBeFalse()
            ->and(User::query()->where('email', 'accomplice@example.test')->exists())->toBeFalse();
    });

    it('assigns a role whose permissions the admin holds', function (): void {
        // `users.manage` covers `users.read`, as it does on the routes.
        $narrower = operator([AdminPermission::USERS_READ, AdminPermission::SERVERS_READ])->adminRole;
        $customer = User::factory()->create();

        $this->actingAs($this->billing)
            ->withSession(confirmedSession())
            ->patchJson("/api/admin/users/{$customer->id}", [
                'name' => $customer->name,
                'email' => $customer->email,
                'admin_role_id' => $narrower->id,
            ])
            ->assertOk();

        $this->actingAs($this->billing)
            ->withSession(confirmedSession())
            ->postJson('/api/admin/users', [
                'name' => 'Colleague',
                'email' => 'colleague@example.test',
                'admin_role_id' => $this->billing->admin_role_id,
            ])
            ->assertSuccessful();

        expect($customer->fresh()->admin_role_id)->toBe($narrower->id)
            ->and(User::query()->where('email', 'colleague@example.test')->sole()->admin_role_id)
            ->toBe($this->billing->admin_role_id);
    });

    it('leaves a full administrator free to make another', function (): void {
        $customer = User::factory()->create();

        $this->actingAs(admin())
            ->withSession(confirmedSession())
            ->patchJson("/api/admin/users/{$customer->id}", [
                'name' => $customer->name,
                'email' => $customer->email,
                'is_root_admin' => true,
            ])
            ->assertOk();

        expect($customer->fresh()->is_root_admin)->toBeTrue();
    });
});

describe('acting on an account', function (): void {
    it('refuses every write on a Superadmin', function (): void {
        $root = fortifiedRoot();
        $password = $root->password;
        // Every users permission there is, so a refusal can only come from the ceiling.
        $operator = operator([AdminPermission::USERS_MANAGE, AdminPermission::USERS_IMPERSONATE]);

        foreach (writesOn($root) as [$method, $uri]) {
            $this->actingAs($operator)
                ->withSession(confirmedSession())
                ->json($method, $uri, [
                    'name' => $root->name,
                    'email' => 'taken-over@example.test',
                    'password' => 'meandering copper thistle vault',
                ])
                ->assertForbidden()
                ->assertJsonPath('message', 'Only a full administrator can manage this account.');
        }

        $root = $root->fresh();

        expect($root)->not->toBeNull()
            ->and($root->password)->toBe($password)
            ->and($root->email)->not->toBe('taken-over@example.test')
            ->and($root->isSuspended())->toBeFalse()
            ->and($root->hasEnabledTwoFactorAuthentication())->toBeTrue()
            ->and($root->passkeys()->count())->toBe(1)
            ->and($root->sshKeys()->count())->toBe(1)
            ->and($root->apiKeys()->count())->toBe(1)
            ->and($root->sessionRecords()->count())->toBe(1)
            ->and($root->oauthConnections()->count())->toBe(1)
            ->and($root->invite()->exists())->toBeFalse();
    });

    it('refuses an account whose role has a permission the admin lacks', function (): void {
        $support = User::factory()->create([
            'admin_role_id' => AdminRole::query()->where('name', 'Support')->value('id'),
        ]);

        $this->actingAs($this->billing)
            ->patchJson("/api/admin/users/{$support->id}", [
                'name' => $support->name,
                'email' => $support->email,
                'password' => 'meandering copper thistle vault',
            ])
            ->assertForbidden()
            ->assertJsonPath('message', "This account's role has permissions yours doesn't, so you can't manage it.");

        $this->actingAs($this->billing)->postJson("/api/admin/users/{$support->id}/invite")->assertForbidden();
        $this->actingAs($this->billing)->postJson("/api/admin/users/{$support->id}/suspend")->assertForbidden();
        $this->actingAs($this->billing)->deleteJson("/api/admin/users/{$support->id}")->assertForbidden();

        expect(Hash::check('password', $support->fresh()->password))->toBeTrue()
            ->and($support->fresh()->isSuspended())->toBeFalse();
    });

    it('refuses to sign in as a Superadmin', function (): void {
        $root = fortifiedRoot();

        $this->actingAs(operator([AdminPermission::USERS_READ, AdminPermission::USERS_IMPERSONATE]))
            ->postJson("/api/admin/users/{$root->id}/generate-sso-token")
            ->assertForbidden();
    });

    it('signs in as an account whose role is within the admin\'s own', function (): void {
        $narrower = operator([AdminPermission::USERS_READ]);

        $this->actingAs(operator([AdminPermission::USERS_READ, AdminPermission::USERS_IMPERSONATE]))
            ->postJson("/api/admin/users/{$narrower->id}/generate-sso-token")
            ->assertSuccessful();
    });

    it('still lets the admin manage a customer', function (): void {
        $customer = User::factory()->create([
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code-one'])),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->actingAs($this->billing)
            ->patchJson("/api/admin/users/{$customer->id}", [
                'name' => $customer->name,
                'email' => $customer->email,
                'password' => 'meandering copper thistle vault',
            ])
            ->assertOk();
        $this->actingAs($this->billing)->deleteJson("/api/admin/users/{$customer->id}/two-factor")->assertNoContent();
        $this->actingAs($this->billing)->postJson("/api/admin/users/{$customer->id}/invite")->assertOk();
        $this->actingAs($this->billing)->postJson("/api/admin/users/{$customer->id}/suspend")->assertOk();
        $this->actingAs($this->billing)->postJson("/api/admin/users/{$customer->id}/unsuspend")->assertOk();
        $this->actingAs($this->billing)->deleteJson("/api/admin/users/{$customer->id}")->assertNoContent();

        expect(User::query()->whereKey($customer->id)->exists())->toBeFalse();
    });

    it('lets the admin manage an account whose role is within its own', function (): void {
        // A subset of Billing's permissions, and Billing itself: an equal is within reach too.
        foreach ([operator([AdminPermission::USERS_READ, AdminPermission::OVERVIEW_READ]), User::factory()->create([
            'admin_role_id' => $this->billing->admin_role_id,
        ])] as $target) {
            $this->actingAs($this->billing)
                ->patchJson("/api/admin/users/{$target->id}", [
                    'name' => 'Renamed',
                    'email' => $target->email,
                    'password' => 'meandering copper thistle vault',
                ])
                ->assertOk();

            $this->actingAs($this->billing)->postJson("/api/admin/users/{$target->id}/suspend")->assertOk();

            // The role is left alone: the ceiling reads `is_root_admin` before the update.
            expect($target->fresh()->name)->toBe('Renamed')
                ->and($target->fresh()->admin_role_id)->toBe($target->admin_role_id)
                ->and($target->fresh()->isSuspended())->toBeTrue();
        }
    });

    it('leaves a full administrator free to act on another', function (): void {
        $root = fortifiedRoot();

        $this->actingAs(admin())->deleteJson("/api/admin/users/{$root->id}/two-factor")->assertNoContent();
        $this->actingAs(admin())->postJson("/api/admin/users/{$root->id}/suspend")->assertOk();

        expect($root->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse()
            ->and($root->fresh()->isSuspended())->toBeTrue();
    });

    it('404s a passkey addressed through another account', function (): void {
        // The URL names an account in reach; the passkey belongs to one that isn't.
        $root = fortifiedRoot();
        $customer = User::factory()->create();
        $passkey = $root->passkeys()->sole();

        $this->actingAs($this->billing)
            ->deleteJson("/api/admin/users/{$customer->id}/passkeys/{$passkey->id}")
            ->assertNotFound();

        expect(Passkey::query()->whereKey($passkey->id)->exists())->toBeTrue();
    });
});

describe('an invite issued by an admin in reach', function (): void {
    it('can\'t be used past the account\'s second factor', function (): void {
        $customer = User::factory()->create([
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code-one'])),
            'two_factor_confirmed_at' => now(),
        ]);

        $link = $this->actingAs($this->billing)
            ->postJson("/api/admin/users/{$customer->id}/invite")
            ->assertOk()
            ->json('data.link');

        auth()->logout();

        $this->postJson('/api/auth/invite/'.Str::afterLast($link, '/'), [
            'password' => 'meandering copper thistle vault',
            'password_confirmation' => 'meandering copper thistle vault',
        ])
            ->assertOk()
            ->assertExactJson(['two_factor' => true]);

        $this->assertGuest();
    });

    it('is still refused for an account out of reach', function (): void {
        $root = fortifiedRoot();

        $this->actingAs($this->billing)->postJson("/api/admin/users/{$root->id}/invite")->assertForbidden();

        expect($root->invite()->exists())->toBeFalse();
    });
});

/**
 * An application token scoped to `$abilities`, owned by the panel the way the Tokens page mints one.
 *
 * @param  list<string>  $abilities
 */
function ceilingToken(array $abilities): string
{
    return app(CreateApplicationTokenService::class)->handle(admin(), 'integration', $abilities)->plainTextToken;
}

/** Every scoped ability there is. Short of `*`, so a refusal can only come from the ceiling. */
function everyScopedAbility(): array
{
    return array_map(fn (string $resource) => "{$resource}:*", TokenAbilities::RESOURCES);
}

describe('an API token', function (): void {
    it('can\'t make a Superadmin without full access, however it is asked', function (array $payload): void {
        $this->withToken(ceilingToken(['users:write']))
            ->postJson('/api/application/v1/users', [
                'name' => 'Escalated',
                'email' => 'escalated@example.test',
                'password' => 'meandering copper thistle vault',
                ...$payload,
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Only a token with full access can assign the Superadmin role.');

        $customer = User::factory()->create();

        $this->withToken(ceilingToken(everyScopedAbility()))
            ->patchJson("/api/application/v1/users/{$customer->id}", [
                'name' => $customer->name,
                'email' => $customer->email,
                ...$payload,
            ])
            ->assertForbidden();

        expect(User::query()->where('email', 'escalated@example.test')->exists())->toBeFalse()
            ->and($customer->fresh()->isAdmin())->toBeFalse();
    })->with([
        'is_root_admin' => [['is_root_admin' => true]],
        'admin_role_id' => [fn () => ['admin_role_id' => AdminRole::superadmin()->id]],
    ]);

    it('can\'t assign a role holding a permission its abilities don\'t cover', function (): void {
        // Billing holds `users.manage`, which also governs /admin-roles, and reads beyond users.
        $billing = AdminRole::query()->where('name', 'Billing')->sole();
        $customer = User::factory()->create();

        $this->withToken(ceilingToken(['users:write']))
            ->patchJson("/api/application/v1/users/{$customer->id}", [
                'name' => $customer->name,
                'email' => $customer->email,
                'admin_role_id' => $billing->id,
            ])
            ->assertForbidden()
            ->assertJsonPath('message', "The {$billing->name} role has permissions this token doesn't, so it can't assign it.");

        expect($customer->fresh()->isAdmin())->toBeFalse();
    });

    it('can\'t assign tokens.manage with any scoped ability, since no token reaches /tokens', function (): void {
        $everythingButTokens = operator(array_values(array_filter(
            AdminPermission::cases(),
            fn (AdminPermission $permission) => $permission !== AdminPermission::TOKENS_MANAGE,
        )))->adminRole;
        $withTokens = operator([AdminPermission::TOKENS_MANAGE])->adminRole;
        $token = ceilingToken(everyScopedAbility());

        foreach ([$withTokens->id => 403, $everythingButTokens->id => 200] as $roleId => $status) {
            $customer = User::factory()->create();

            $this->withToken($token)
                ->patchJson("/api/application/v1/users/{$customer->id}", [
                    'name' => $customer->name,
                    'email' => $customer->email,
                    'admin_role_id' => $roleId,
                ])
                ->assertStatus($status);
        }
    });

    it('refuses every write on a Superadmin without full access', function (): void {
        $root = fortifiedRoot();
        $password = $root->password;
        $token = ceilingToken(everyScopedAbility());

        foreach (writesOn($root, 'api/application/v1') as [$method, $uri]) {
            // Fields sent to a write that takes none are refused before anything else.
            $this->withToken($token)
                ->json($method, $uri, in_array($method, ['PUT', 'PATCH'], true) ? [
                    'name' => $root->name,
                    'email' => 'taken-over@example.test',
                    'password' => 'meandering copper thistle vault',
                ] : [])
                ->assertForbidden()
                ->assertJsonPath('message', 'Only a token with full access can manage this account.');
        }

        $root = $root->fresh();

        expect($root->password)->toBe($password)
            ->and($root->email)->not->toBe('taken-over@example.test')
            ->and($root->isSuspended())->toBeFalse()
            ->and($root->hasEnabledTwoFactorAuthentication())->toBeTrue()
            ->and($root->passkeys()->count())->toBe(1)
            ->and($root->invite()->exists())->toBeFalse();
    });

    it('assigns a role its abilities cover, and manages the role\'s holders', function (): void {
        // `users.read` also governs /admin-roles, and `servers.read` every servers group.
        $narrow = operator([AdminPermission::USERS_READ, AdminPermission::SERVERS_READ]);
        $token = ceilingToken([
            'users:write', 'admin-roles:read',
            'servers:read', 'server-presets:read', 'backups:read', 'backup-policies:read', 'firewall-policies:read',
        ]);
        $customer = User::factory()->create();

        $this->withToken($token)
            ->patchJson("/api/application/v1/users/{$customer->id}", [
                'name' => $customer->name,
                'email' => $customer->email,
                'admin_role_id' => $narrow->admin_role_id,
            ])
            ->assertOk();

        $this->withToken($token)
            ->postJson('/api/application/v1/users', [
                'name' => 'Colleague',
                'email' => 'colleague@example.test',
                'password' => 'meandering copper thistle vault',
                'admin_role_id' => $narrow->admin_role_id,
            ])
            ->assertSuccessful();

        $this->withToken($token)
            ->patchJson("/api/application/v1/users/{$narrow->id}", [
                'name' => $narrow->name,
                'email' => $narrow->email,
                'password' => 'meandering copper thistle vault',
            ])
            ->assertOk();
        $this->withToken($token)->postJson("/api/application/v1/users/{$narrow->id}/invite")->assertOk();
        $this->withToken($token)->postJson("/api/application/v1/users/{$narrow->id}/generate-sso-token")->assertSuccessful();
        $this->withToken($token)->postJson("/api/application/v1/users/{$narrow->id}/suspend")->assertOk();

        expect($customer->fresh()->admin_role_id)->toBe($narrow->admin_role_id)
            ->and(User::query()->where('email', 'colleague@example.test')->sole()->admin_role_id)->toBe($narrow->admin_role_id)
            ->and(Hash::check('meandering copper thistle vault', $narrow->fresh()->password))->toBeTrue()
            ->and($narrow->fresh()->isSuspended())->toBeTrue();
    });

    it('refuses an account whose role has a permission its abilities don\'t cover', function (): void {
        $network = operator([AdminPermission::USERS_READ, AdminPermission::NODES_READ]);
        $token = ceilingToken(['users:write', 'admin-roles:read']);

        $this->withToken($token)
            ->patchJson("/api/application/v1/users/{$network->id}", [
                'name' => $network->name,
                'email' => $network->email,
                'password' => 'meandering copper thistle vault',
            ])
            ->assertForbidden()
            ->assertJsonPath('message', "This account's role has permissions this token doesn't, so it can't manage it.");

        $this->withToken($token)->postJson("/api/application/v1/users/{$network->id}/generate-sso-token")->assertForbidden();
        $this->withToken($token)->deleteJson("/api/application/v1/users/{$network->id}")->assertForbidden();

        expect(Hash::check('password', $network->fresh()->password))->toBeTrue();
    });

    it('can\'t author a role without full access', function (): void {
        // Otherwise it could widen a role whose holders it reaches, after taking one of them over.
        $role = operator([AdminPermission::USERS_READ])->adminRole;
        $token = ceilingToken(['users:write', 'admin-roles:write']);

        $this->withToken($token)
            ->postJson('/api/application/v1/admin-roles', [
                'name' => 'Everything',
                'description' => null,
                'permissions' => AdminPermission::values(),
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Only a token with full access can author roles.');

        $this->withToken($token)
            ->putJson("/api/application/v1/admin-roles/{$role->uuid}", [
                'name' => $role->name,
                'description' => null,
                'permissions' => AdminPermission::values(),
            ])
            ->assertForbidden();

        expect($role->fresh()->permissions)->toBe([AdminPermission::USERS_READ->value]);
    });

    it('holds a Superadmin\'s own token to its abilities too', function (): void {
        $token = admin()->createToken('integration', ApiKeyType::APPLICATION, ['users:write'])->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/application/v1/users', [
                'name' => 'Escalated',
                'email' => 'escalated@example.test',
                'is_root_admin' => true,
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Only a token with full access can assign the Superadmin role.');
    });

    it('leaves a token with full access free to make and act on a Superadmin', function (): void {
        $root = fortifiedRoot();
        $customer = User::factory()->create();
        $token = ceilingToken(['*']);

        $this->withToken($token)
            ->postJson('/api/application/v1/users', [
                'name' => 'Another root',
                'email' => 'another-root@example.test',
                'is_root_admin' => true,
            ])
            ->assertSuccessful();
        $this->withToken($token)
            ->patchJson("/api/application/v1/users/{$customer->id}", [
                'name' => $customer->name,
                'email' => $customer->email,
                'admin_role_id' => AdminRole::superadmin()->id,
            ])
            ->assertOk();
        $this->withToken($token)
            ->patchJson("/api/application/v1/users/{$root->id}", [
                'name' => $root->name,
                'email' => $root->email,
                'password' => 'meandering copper thistle vault',
            ])
            ->assertOk();
        $this->withToken($token)->deleteJson("/api/application/v1/users/{$root->id}/two-factor")->assertNoContent();
        $this->withToken($token)->postJson("/api/application/v1/users/{$root->id}/invite")->assertOk();
        $this->withToken($token)->postJson("/api/application/v1/users/{$root->id}/generate-sso-token")->assertSuccessful();
        $this->withToken($token)->postJson("/api/application/v1/users/{$root->id}/suspend")->assertOk();

        expect(User::query()->where('email', 'another-root@example.test')->sole()->is_root_admin)->toBeTrue()
            ->and($customer->fresh()->is_root_admin)->toBeTrue()
            ->and($root->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse()
            ->and($root->fresh()->isSuspended())->toBeTrue();
    });
});

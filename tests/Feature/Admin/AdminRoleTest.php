<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Api\ApiKeyType;
use App\Models\AdminRole;
use App\Models\Node;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

/**
 * Fine-grained admin permissions, in place of the single `is_root_admin` bit.
 */
beforeEach(function (): void {
    fakeProxmox();
});

it('migrates an existing root admin onto the unrestricted role', function (): void {
    // `is_root_admin` is no longer a column; the accessor over `admin_role_id` is what keeps the
    // provisioning paths that say it -- p:make-user, the seeders, the Application API -- meaning
    // what they always meant.
    $admin = User::factory()->create(['is_root_admin' => true]);

    expect($admin->admin_role_id)->toBe(AdminRole::superadmin()->id)
        ->and($admin->is_root_admin)->toBeTrue()
        ->and($admin->isAdmin())->toBeTrue();

    foreach (AdminPermission::cases() as $permission) {
        expect($admin->hasAdminPermission($permission))->toBeTrue();
    }
});

it('keeps an existing root admin able to reach everything', function (): void {
    $admin = admin();

    foreach ([
        '/api/admin/overview',
        '/api/admin/audit-logs',
        '/api/admin/nodes',
        '/api/admin/servers',
        '/api/admin/users',
        '/api/admin/admin-roles',
        '/api/admin/isos',
        '/api/admin/image-groups',
        '/api/admin/address-block-groups',
        '/api/admin/tokens',
        '/api/admin/settings/account',
        '/api/admin/settings/permissions',
    ] as $endpoint) {
        expect($this->actingAs($admin)->getJson($endpoint)->status())
            ->not->toBe(403, "root admin was refused {$endpoint}");
    }
});

it('shuts the admin area to an account with no role', function (): void {
    $this->actingAs(User::factory()->create())
        ->getJson('/api/admin/overview')
        ->assertForbidden();
});

it('admits a role only to what it holds', function (): void {
    $support = operator([AdminPermission::SERVERS_READ]);

    $this->actingAs($support)->getJson('/api/admin/servers')->assertOk();
    $this->actingAs($support)->getJson('/api/admin/nodes')->assertForbidden();
    $this->actingAs($support)->getJson('/api/admin/users')->assertForbidden();
});

it('treats manage as implying read on the same resource', function (): void {
    $network = operator([AdminPermission::NODES_MANAGE]);

    $this->actingAs($network)->getJson('/api/admin/nodes')->assertOk();
    $node = Node::factory()->create();
    $this->actingAs($network)->postJson("/api/admin/nodes/{$node->id}/test-connection", [])
        ->assertStatus(422);
});

it('does not let read imply write', function (): void {
    $this->actingAs(operator([AdminPermission::ISOS_READ]))
        ->postJson('/api/admin/isos', [])
        ->assertForbidden();
});

it('folds a resource\'s siblings in with it', function (): void {
    // Storages and clusters are part of administering nodes; presets and a stray backup part of
    // administering servers. Neither is its own permission an operator has to think about.
    $network = operator([AdminPermission::NODES_READ]);
    $this->actingAs($network)->getJson('/api/admin/storages')->assertOk();

    $fleet = operator([AdminPermission::SERVERS_READ]);
    $this->actingAs($fleet)->getJson('/api/admin/server-presets')->assertOk();
});

describe('the support carve-out', function (): void {
    it('lets a power-only role restart a server it cannot otherwise change', function (): void {
        [, , $server] = createServerModel();
        $support = operator([AdminPermission::SERVERS_READ, AdminPermission::SERVERS_POWER]);

        expect($this->actingAs($support)
            ->postJson("/api/admin/servers/{$server->id}/power", ['command' => 'restart'])
            ->status())->not->toBe(403);

        $this->actingAs($support)
            ->deleteJson("/api/admin/servers/{$server->id}")
            ->assertForbidden();
    });

    it('does not hand power out with plain read access', function (): void {
        [, , $server] = createServerModel();

        $this->actingAs(operator([AdminPermission::SERVERS_READ]))
            ->postJson("/api/admin/servers/{$server->id}/power", ['command' => 'restart'])
            ->assertForbidden();
    });
});

describe('impersonation', function (): void {
    it('is not part of managing users', function (): void {
        $target = User::factory()->create();

        $this->actingAs(operator([AdminPermission::USERS_MANAGE]))
            ->postJson("/api/admin/users/{$target->id}/generate-sso-token")
            ->assertForbidden();
    });

    it('is its own permission', function (): void {
        $target = User::factory()->create();

        $this->actingAs(operator([AdminPermission::USERS_IMPERSONATE]))
            ->postJson("/api/admin/users/{$target->id}/generate-sso-token")
            ->assertSuccessful();
    });
});

it('ships four roles an operator can assign without building one', function (): void {
    $names = AdminRole::query()->where('is_system', true)->orderBy('id')->pluck('name')->all();

    expect($names)->toBe(['Superadmin', 'Support', 'Billing', 'Network']);
});

it('refuses to delete a built-in role', function (): void {
    $role = AdminRole::query()->where('name', 'Support')->firstOrFail();

    $this->actingAs(admin())
        ->deleteJson("/api/admin/admin-roles/{$role->uuid}")
        ->assertConflict();
});

it('leaves deleting roles to a full administrator', function (): void {
    $role = AdminRole::create(['name' => 'Unused', 'permissions' => ['nodes.read']]);

    $this->actingAs(operator([AdminPermission::USERS_MANAGE]))
        ->deleteJson("/api/admin/admin-roles/{$role->uuid}")
        ->assertForbidden();
    $this->actingAs(admin())
        ->deleteJson("/api/admin/admin-roles/{$role->uuid}")
        ->assertNoContent();
});

it('refuses to delete a role somebody still holds', function (): void {
    $holder = operator([AdminPermission::USERS_READ]);

    $this->actingAs(admin())
        ->deleteJson("/api/admin/admin-roles/{$holder->adminRole->uuid}")
        ->assertConflict();
});

it('refuses to rewrite a built-in role\'s permissions', function (): void {
    $role = AdminRole::query()->where('name', 'Support')->firstOrFail();

    $this->actingAs(admin())
        ->putJson("/api/admin/admin-roles/{$role->uuid}", [
            'name' => 'Support',
            'description' => $role->description,
            'permissions' => [AdminPermission::TOKENS_MANAGE->value],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrorFor('permissions');
});

describe('the superadmin role', function (): void {
    it('can be renamed by sending back the permissions the API reports', function (): void {
        $role = AdminRole::superadmin();

        // It stores no permissions but reports the whole catalog, which is what the edit dialog
        // sends back.
        $reported = $this->actingAs(admin())
            ->getJson("/api/admin/admin-roles/{$role->uuid}")
            ->assertOk()
            ->json('data.permissions');

        expect($reported)->toHaveCount(count(AdminPermission::cases()));

        $this->actingAs(admin())
            ->putJson("/api/admin/admin-roles/{$role->uuid}", [
                'name' => 'Owner',
                'description' => $role->description,
                'permissions' => array_reverse($reported),
            ])
            ->assertSuccessful()
            ->assertJsonPath('data.name', 'Owner');

        $role->refresh();

        expect($role->name)->toBe('Owner')
            ->and($role->permissions)->toBe([])
            ->and($role->is_superadmin)->toBeTrue();
    });

    it('still refuses a change to its permissions', function (): void {
        $role = AdminRole::superadmin();
        $fewer = array_values(array_filter(
            AdminPermission::values(),
            fn (string $p) => $p !== AdminPermission::TOKENS_MANAGE->value,
        ));

        foreach ([$fewer, []] as $permissions) {
            $this->actingAs(admin())
                ->putJson("/api/admin/admin-roles/{$role->uuid}", [
                    'name' => 'Owner',
                    'description' => $role->description,
                    'permissions' => $permissions,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrorFor('permissions');
        }

        expect($role->fresh()->name)->toBe(AdminRole::SUPERADMIN);
    });
});

it('lets an operator clone a built-in role and edit the copy', function (): void {
    $support = AdminRole::query()->where('name', 'Support')->firstOrFail();

    $this->actingAs(admin())
        ->postJson('/api/admin/admin-roles', [
            'name' => 'Support and Network',
            'description' => null,
            'permissions' => [
                ...$support->permissions,
                AdminPermission::NODES_MANAGE->value,
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.is_system', false);

    $clone = AdminRole::query()->where('name', 'Support and Network')->firstOrFail();

    expect($clone->grants(AdminPermission::SERVERS_POWER))->toBeTrue()
        ->and($clone->grants(AdminPermission::NODES_MANAGE))->toBeTrue();
});

describe('editing a role in use', function (): void {
    it('refuses to add a permission until the admin confirms their identity', function (): void {
        $role = operator([AdminPermission::SERVERS_READ])->adminRole;
        $payload = [
            'name' => $role->name,
            'description' => null,
            'permissions' => [AdminPermission::SERVERS_READ->value, AdminPermission::SETTINGS_MANAGE->value],
        ];

        $this->actingAs(admin())
            ->putJson("/api/admin/admin-roles/{$role->uuid}", $payload)
            ->assertForbidden();

        expect($role->fresh()->permissions)->toBe([AdminPermission::SERVERS_READ->value]);

        $this->actingAs(admin())
            ->withSession(confirmedSession())
            ->putJson("/api/admin/admin-roles/{$role->uuid}", $payload)
            ->assertSuccessful();

        expect($role->fresh()->grants(AdminPermission::SETTINGS_MANAGE))->toBeTrue();
    });

    it('lets a permission be removed or the role renamed without confirming', function (): void {
        $role = operator([AdminPermission::SERVERS_READ, AdminPermission::NODES_READ])->adminRole;

        $this->actingAs(admin())
            ->putJson("/api/admin/admin-roles/{$role->uuid}", [
                'name' => 'Renamed',
                'description' => null,
                'permissions' => [AdminPermission::SERVERS_READ->value],
            ])
            ->assertSuccessful();

        expect($role->fresh()->permissions)->toBe([AdminPermission::SERVERS_READ->value]);
    });

    it('lets a role nobody holds gain permissions without confirming', function (): void {
        $role = AdminRole::create(['name' => 'Unused', 'permissions' => []]);

        $this->actingAs(admin())
            ->putJson("/api/admin/admin-roles/{$role->uuid}", [
                'name' => 'Unused',
                'description' => null,
                'permissions' => [AdminPermission::SETTINGS_MANAGE->value],
            ])
            ->assertSuccessful();
    });
});

it('keeps authoring roles to a full administrator', function (): void {
    // Three of the permissions are each a path back to full control, so an operator who could
    // mint a role holding them could promote themselves in one step.
    $this->actingAs(operator([AdminPermission::USERS_MANAGE]))
        ->postJson('/api/admin/admin-roles', [
            'name' => 'Backdoor',
            'description' => null,
            'permissions' => [AdminPermission::TOKENS_MANAGE->value],
        ])
        ->assertForbidden();

    // Reading them is part of managing accounts, because assigning one needs the list.
    $this->actingAs(operator([AdminPermission::USERS_READ]))
        ->getJson('/api/admin/admin-roles')
        ->assertOk();
});

it('rejects a permission that is not in the catalog', function (): void {
    $this->actingAs(admin())
        ->postJson('/api/admin/admin-roles', [
            'name' => 'Nonsense',
            'description' => null,
            'permissions' => ['everything.always'],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrorFor('permissions.0');
});

describe('assigning a role', function (): void {
    it('revokes the API tokens an account held under its old role', function (): void {
        $target = operator([AdminPermission::NODES_MANAGE]);
        $target->createToken('old', ApiKeyType::ACCOUNT);

        $this->actingAs(admin())
            ->patchJson("/api/admin/users/{$target->id}", [
                'name' => $target->name,
                'email' => $target->email,
                'admin_role_id' => null,
            ])
            ->assertSuccessful();

        expect($target->fresh()->isAdmin())->toBeFalse()
            ->and($target->tokens()->count())->toBe(0);
    });

    it('refuses to change the role on your own account', function (): void {
        $self = admin();

        $this->actingAs($self)
            ->patchJson("/api/admin/users/{$self->id}", [
                'name' => $self->name,
                'email' => $self->email,
                'admin_role_id' => null,
            ])
            ->assertConflict();

        expect($self->fresh()->isAdmin())->toBeTrue();
    });

    it('refuses to grant a role until the admin confirms their identity', function (): void {
        $target = User::factory()->create();
        $role = operator([AdminPermission::SERVERS_READ])->adminRole;

        $this->actingAs(admin())
            ->patchJson("/api/admin/users/{$target->id}", [
                'name' => $target->name,
                'email' => $target->email,
                'admin_role_id' => $role->id,
            ])
            ->assertForbidden();

        expect($target->fresh()->admin_role_id)->toBeNull();

        $this->actingAs(admin())
            ->withSession(confirmedSession())
            ->patchJson("/api/admin/users/{$target->id}", [
                'name' => $target->name,
                'email' => $target->email,
                'admin_role_id' => $role->id,
            ])
            ->assertSuccessful();

        expect($target->fresh()->admin_role_id)->toBe($role->id);
    });

    it('gates swapping one role for another, too', function (): void {
        $target = operator([AdminPermission::SERVERS_READ]);

        $this->actingAs(admin())
            ->patchJson("/api/admin/users/{$target->id}", [
                'name' => $target->name,
                'email' => $target->email,
                'admin_role_id' => AdminRole::superadmin()->id,
            ])
            ->assertForbidden();

        expect($target->fresh()->is_root_admin)->toBeFalse();
    });

    it('refuses to create an account with a role until the admin confirms their identity', function (): void {
        Notification::fake();
        $payload = [
            'name' => 'New Operator',
            'email' => 'operator@example.test',
            'admin_role_id' => AdminRole::superadmin()->id,
        ];

        $this->actingAs(admin())->postJson('/api/admin/users', $payload)->assertForbidden();

        expect(User::query()->where('email', 'operator@example.test')->exists())->toBeFalse();

        $this->actingAs(admin())
            ->withSession(confirmedSession())
            ->postJson('/api/admin/users', $payload)
            ->assertSuccessful();

        expect(User::query()->where('email', 'operator@example.test')->sole()->is_root_admin)->toBeTrue();
    });

    it('still accepts the is_root_admin field the Application API has always taken', function (): void {
        $target = User::factory()->create();
        // A token has no password prompt to answer, so it clears the identity gate on its own.
        $token = admin()->createToken('integration', ApiKeyType::APPLICATION)->plainTextToken;

        $this->withToken($token)
            ->patchJson("/api/application/v1/users/{$target->id}", [
                'name' => $target->name,
                'email' => $target->email,
                'is_root_admin' => true,
            ])
            ->assertSuccessful();

        expect($target->fresh()->admin_role_id)->toBe(AdminRole::superadmin()->id);
    });

    it('leaves the role alone when the payload mentions neither field', function (): void {
        $target = operator([AdminPermission::USERS_READ]);
        $roleId = $target->admin_role_id;

        $this->actingAs(admin())
            ->patchJson("/api/admin/users/{$target->id}", [
                'name' => 'Renamed',
                'email' => $target->email,
            ])
            ->assertSuccessful();

        expect($target->fresh()->admin_role_id)->toBe($roleId);
    });
});

it('intersects a token\'s abilities with its owner\'s role', function (): void {
    // Two gates, both enforced: the token scopes the credential, the role scopes the account.
    $operator = operator([AdminPermission::ISOS_READ]);
    $token = $operator->createToken('scoped', ApiKeyType::ACCOUNT, ['*']);

    $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
        ->getJson('/api/application/v1/isos')
        ->assertOk();

    // The wildcard ability does not widen what the account may do.
    $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
        ->getJson('/api/application/v1/nodes')
        ->assertForbidden();
});

<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Api\ApiKeyType;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\PersonalAccessToken;
use App\Models\Server;
use App\Models\SystemActor;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use App\Services\Users\UserDeletionService;
use Illuminate\Support\Facades\Http;

/**
 * v2 panel-wide (application) tokens: owned by the system actor, not the minting admin, so they
 * survive that admin's deletion.
 */
function mintApplicationToken(User $admin, string $name = 'ci'): PersonalAccessToken
{
    app(CreateApplicationTokenService::class)->handle($admin, $name);

    return PersonalAccessToken::query()->latest('id')->firstOrFail();
}

it('mints an application token owned by the system actor, not the admin', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);

    $response = $this->actingAs($admin)
        ->withSession(confirmedSession())
        ->postJson('/api/admin/tokens', ['name' => 'deploy-bot'])
        ->assertSuccessful();

    $token = PersonalAccessToken::query()->latest('id')->firstOrFail();

    expect($token->tokenable)->toBeInstanceOf(SystemActor::class)
        ->and($token->type)->toBe(ApiKeyType::APPLICATION)
        ->and($token->created_by)->toBe($admin->id);

    $response->assertJsonPath('data.created_by.id', $admin->id);
});

it('keeps the token working after the creating admin is deleted', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $plain = app(CreateApplicationTokenService::class)
        ->handle($admin, 'survivor')->plainTextToken;

    app(UserDeletionService::class)->delete($admin);

    $token = PersonalAccessToken::query()->latest('id')->firstOrFail();
    expect($token->fresh()->created_by)->toBeNull(); // audit link nulled, token intact

    // It still authenticates and reaches the admin surface.
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->getJson('/api/application/v1/isos')
        ->assertOk();
});

it('forbids an application token from managing tokens', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $plain = app(CreateApplicationTokenService::class)
        ->handle($admin, 'no-self-manage')->plainTextToken;

    $this->withHeader('Authorization', "Bearer {$plain}")
        ->getJson('/api/application/v1/tokens')
        ->assertForbidden();
});

it('reuses the single system actor across tokens', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);

    mintApplicationToken($admin, 'a');
    mintApplicationToken($admin, 'b');

    expect(SystemActor::query()->count())->toBe(1)
        ->and(PersonalAccessToken::query()->distinct()->pluck('tokenable_id')->all())->toBe([SystemActor::instance()->id]);
});

function applicationBearer(): string
{
    $admin = User::factory()->create(['is_root_admin' => true]);

    return app(CreateApplicationTokenService::class)->handle($admin, 'writes')->plainTextToken;
}

it('creates a network interface with an application token', function (): void {
    $node = Node::factory()->create();

    $this->withToken(applicationBearer())
        ->postJson("/api/application/v1/nodes/{$node->id}/network-interfaces", [
            'name' => 'vmbr1',
            'is_vlan_aware' => false,
        ])
        ->assertCreated();
});

it('deletes a network interface with an application token', function (): void {
    $node = Node::factory()->create();
    $interface = NetworkInterface::factory()->for($node)->create();

    $this->withToken(applicationBearer())
        ->deleteJson("/api/application/v1/nodes/{$node->id}/network-interfaces/{$interface->id}")
        ->assertNoContent();
});

it('attaches and detaches a node with an application token', function (): void {
    $node = Node::factory()->create();
    $interface = NetworkInterface::factory()->for($node)->create();
    $group = AddressBlockGroup::factory()->create();
    $token = applicationBearer();

    $this->withToken($token)
        ->postJson("/api/application/v1/address-block-groups/{$group->id}/nodes", [
            'network_interface_id' => $interface->id,
        ])
        ->assertNoContent();

    $this->withToken($token)
        ->deleteJson("/api/application/v1/address-block-groups/{$group->id}/nodes/{$node->id}")
        ->assertNoContent();

    expect($group->networkInterfaces()->exists())->toBeFalse();
});

it('detaches a node whose servers use the pool, and they keep their addresses', function (): void {
    [, $node, $server] = createServerModel();
    $interface = NetworkInterface::factory()->for($node)->create();
    $group = AddressBlockGroup::factory()->create();
    $group->networkInterfaces()->attach($interface);
    $block = AddressBlock::factory()->create(['address_block_group_id' => $group->id]);
    $address = Address::factory()->create(['address_block_id' => $block->id, 'server_id' => $server->id]);
    $token = applicationBearer();

    $this->withToken($token)
        ->getJson("/api/application/v1/address-block-groups/{$group->id}/nodes")
        ->assertJsonPath('data.0.pool_servers_count', 1);

    $this->withToken($token)
        ->deleteJson("/api/application/v1/address-block-groups/{$group->id}/nodes/{$node->id}")
        ->assertNoContent();

    expect($group->networkInterfaces()->exists())->toBeFalse()
        ->and($address->fresh()->server_id)->toBe($server->id);
});

it('deletes an address block and its group with an application token', function (): void {
    $group = AddressBlockGroup::factory()->create();
    $block = AddressBlock::factory()->create(['address_block_group_id' => $group->id]);
    $token = applicationBearer();

    $this->withToken($token)
        ->deleteJson("/api/application/v1/address-block-groups/{$group->id}/address-blocks/{$block->id}")
        ->assertNoContent();

    $this->withToken($token)
        ->deleteJson("/api/application/v1/address-block-groups/{$group->id}")
        ->assertNoContent();
});

it('creates an admin role with an application token', function (): void {
    $this->withToken(applicationBearer())
        ->postJson('/api/application/v1/admin-roles', [
            'name' => 'Provisioning',
            'description' => null,
            'permissions' => [AdminPermission::SERVERS_MANAGE->value],
        ])
        ->assertSuccessful();
});

it('sends a power command with an application token', function (): void {
    fakeProxmox();
    [, , $server] = createServerModel();

    $this->withToken(applicationBearer())
        ->postJson("/api/application/v1/servers/{$server->uuid}/power", ['command' => 'start'])
        ->assertNoContent();
});

it('keeps an application token out of the client server API', function (): void {
    fakeProxmox();
    $token = applicationBearer();
    [, , $server] = createServerModel();

    // The owner shares the system actor's id, which is what used to let the token through.
    $actorId = SystemActor::instance()->id;
    $owner = User::query()->find($actorId) ?? User::factory()->create(['id' => $actorId]);
    Server::query()->whereKey($server->id)->update(['user_id' => $owner->id]);

    $this->withToken($token)
        ->postJson("/api/client/v1/servers/{$server->uuid}/power", ['command' => 'start'])
        ->assertForbidden();

    Http::assertNothingSent();
});

it('needs a confirmed identity to create, change or revoke a token', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $token = app(CreateApplicationTokenService::class)->handle($admin, 'ci', allowedNetworks: ['198.51.100.10'])->accessToken;

    $this->actingAs($admin);
    $this->getJson('/api/admin/tokens')->assertOk();
    $this->postJson('/api/admin/tokens', ['name' => 'x'])->assertForbidden();
    $this->putJson("/api/admin/tokens/{$token->id}", ['allowed_networks' => []])->assertForbidden();
    $this->deleteJson("/api/admin/tokens/{$token->id}")->assertForbidden();

    expect(PersonalAccessToken::query()->sole()->allowed_networks)->toBe(['198.51.100.10']);
});

it('refuses an empty list of abilities instead of giving full access', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)->withSession(confirmedSession());
    $this->postJson('/api/admin/tokens', ['name' => 'x', 'abilities' => []])->assertJsonValidationErrorFor('abilities');
    $this->postJson('/api/client/v1/account/api-keys', ['name' => 'x', 'abilities' => []])
        ->assertJsonValidationErrorFor('abilities');
});

it('refuses a token while its creator is suspended or can\'t manage tokens', function (): void {
    $creator = operator([AdminPermission::TOKENS_MANAGE]);
    $roleId = $creator->admin_role_id;
    $token = app(CreateApplicationTokenService::class)->handle($creator, 'ci')->plainTextToken;
    $call = function () use ($token) {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/api/application/v1/isos');
    };

    $call()->assertOk();

    $creator->forceFill(['admin_role_id' => null])->save();
    $call()->assertForbidden()->assertJsonPath('code', 'token_creator_blocked');

    $creator->forceFill(['admin_role_id' => $roleId, 'suspended_at' => now()])->save();
    $call()->assertForbidden();

    $creator->forceFill(['suspended_at' => null])->save();
    $call()->assertOk();
});

it('keeps a deleted admin\'s tokens only if they still worked', function (): void {
    $service = app(CreateApplicationTokenService::class);
    $current = operator([AdminPermission::TOKENS_MANAGE]);
    $former = User::factory()->create();
    $service->handle($current, 'kept');
    $service->handle($former, 'deleted');

    app(UserDeletionService::class)->delete($current);
    app(UserDeletionService::class)->delete($former);

    expect(PersonalAccessToken::query()->pluck('name')->all())->toBe(['kept']);
});

it('turns an application token away from the client API', function (): void {
    $token = app(CreateApplicationTokenService::class)->handle(null, 'ci')->plainTextToken;

    $this->withToken($token)->getJson('/api/client/v1/user')->assertForbidden();
    $this->withToken($token)->getJson('/api/client/v1/servers')->assertForbidden();
});

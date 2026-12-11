<?php

use Convoy\Models\Location;
use Convoy\Models\Node;
use Convoy\Models\Template;
use Convoy\Models\TemplateGroup;
use Convoy\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function fakeProxmoxOsType(string $ostype): void
{
    Http::fake(fn (Request $request) => $request->method() === 'GET' && str_ends_with($request->url(), '/config')
        ? Http::response(['data' => ['ostype' => $ostype]], 200)
        : Http::response(['data' => 'dummy-upid'], 200));
}

function templateOnNode(Node $node): Template
{
    $group = TemplateGroup::create(['node_id' => $node->id, 'name' => 'Templates', 'hidden' => false]);

    return Template::create([
        'template_group_id' => $group->id,
        'name' => 'Server 2022',
        'vmid' => 9000,
        'hidden' => false,
    ]);
}

function changePassword(User $user, string $serverUuid, string $password)
{
    return test()->actingAs($user)->putJson("/api/client/servers/{$serverUuid}/settings/auth", [
        'type' => 'password',
        'password' => $password,
    ]);
}

it('rejects a password Proxmox would break on a Windows server', function (string $password, string $error) {
    fakeProxmoxOsType('win11');

    [$user, $_, $_, $server] = createServerModel();

    changePassword($user, $server->uuid, $password)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password' => $error]);

    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
})->with([
    'leading exclamation mark' => ['!Secret123', "On Windows, the password can't start with !."],
    'leading at sign' => ['@Secret123', "On Windows, the password can't start with @."],
    'symbol after leading spaces' => ['  *Secret12', "On Windows, the password can't start with *."],
    'leading dash and space' => ['- Secret12!', "On Windows, the password can't start with - and a space."],
    'merge key before a comment' => ['<< #Secret1', "On Windows, the password can't start with << and a space."],
    'colon and space' => ['Secret1! abc: def', "On Windows, the password can't have a colon before a space or at the end."],
    'trailing colon' => ['Secret1!abc:', "On Windows, the password can't have a colon before a space or at the end."],
    'delete character' => ["Secret1!\x7Fabc", "On Windows, the password can't contain the delete character."],
]);

it('takes the same password on a Linux server', function () {
    fakeProxmoxOsType('l26');

    [$user, $_, $_, $server] = createServerModel();

    changePassword($user, $server->uuid, '!Secret123')->assertNoContent();
});

it('asks Proxmox nothing about a password that is safe everywhere', function (string $password) {
    fakeProxmoxOsType('win11');

    [$user, $_, $_, $server] = createServerModel();

    changePassword($user, $server->uuid, $password)->assertNoContent();

    Http::assertNotSent(fn (Request $request) => $request->method() === 'GET');
})->with([
    'letters first' => 'Secret1!abc',
    'leading hash' => '#Secret1a',
    'leading dollar sign' => '$Secret1a',
    'leading caret' => '^Secret1a',
    'leading dash' => '-Secret1!',
    'colon between characters' => 'Secret1!a:b',
    'hash after a space' => 'Secret1! #abc',
]);

it('rejects it when reinstalling from a Windows template', function () {
    fakeProxmoxOsType('win11');

    [$user, $_, $node, $server] = createServerModel();

    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/settings/reinstall", [
        'template_uuid' => templateOnNode($node)->uuid,
        'account_password' => '!Secret123',
        'start_on_completion' => false,
    ])->assertJsonValidationErrors('account_password');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/qemu/9000/config'));
});

function createServerAsAdmin(Node $node, array $overrides)
{
    return test()->actingAs(User::factory()->create(['root_admin' => true]))->postJson('/api/admin/servers', [
        'name' => 'windows',
        'user_id' => User::factory()->create()->id,
        'node_id' => $node->id,
        'hostname' => 'windows.example.com',
        'limits' => [
            'cpu' => 1,
            'memory' => 1024 * 1024 * 1024,
            'disk' => 10 * 1024 * 1024 * 1024,
            'snapshots' => null,
            'backups' => null,
            'bandwidth' => null,
            'address_ids' => [],
        ],
        'account_password' => 'Secret1! abc: def',
        'start_on_completion' => false,
        ...$overrides,
    ]);
}

it('rejects it when building a server from a Windows template', function () {
    fakeProxmoxOsType('win10');

    $node = Node::factory()->for(Location::factory())->create();

    createServerAsAdmin($node, [
        'vmid' => null,
        'should_create_server' => true,
        'template_uuid' => templateOnNode($node)->uuid,
    ])->assertJsonValidationErrors('account_password');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/qemu/9000/config'));
});

it('rejects it when adopting an existing Windows VM', function () {
    fakeProxmoxOsType('win10');

    $node = Node::factory()->for(Location::factory())->create();

    createServerAsAdmin($node, [
        'vmid' => 4242,
        'should_create_server' => false,
        'template_uuid' => null,
    ])->assertJsonValidationErrors('account_password');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/qemu/4242/config'));
});

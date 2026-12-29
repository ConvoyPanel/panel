<?php

use App\Models\AdminRole;
use App\Models\ImageGroup;
use App\Models\Node;
use App\Models\User;

/*
 * Names people type are refused when they carry a character that changes text direction, the
 * spoof the QA pass found in the server list: a server named "\u{202E}rtl\u{202C}" read as
 * "ltr" everywhere it was shown.
 */

/**
 * Each case gives the caller, the method, the URL and the field holding the name.
 *
 * @return array{User, string, string, string}
 */
dataset('names people type', [
    'server, by its owner' => [function () {
        [$user, , $server] = createServerModel();

        return [$user, 'postJson', "/api/client/v1/servers/{$server->uuid}/settings/rename", 'name'];
    }],
    'server, by an admin' => [function () {
        [, , $server] = createServerModel();

        return [admin(), 'patchJson', "/api/admin/servers/{$server->id}", 'name'];
    }],
    'server hostname, on create' => [fn (): array => [admin(), 'postJson', '/api/admin/servers', 'hostname']],
    'user, on their profile' => [fn (): array => [User::factory()->create(), 'patchJson', '/api/client/v1/account/profile', 'name']],
    'user, by an admin' => [fn (): array => [admin(), 'postJson', '/api/admin/users', 'name']],
    'image group' => [fn (): array => [admin(), 'postJson', '/api/admin/image-groups', 'name']],
    'image' => [function () {
        $group = ImageGroup::create(['name' => 'Debian', 'is_admin_only' => false]);

        return [admin(), 'postJson', "/api/admin/image-groups/{$group->uuid}/images", 'name'];
    }],
    'node' => [fn (): array => [admin(), 'putJson', '/api/admin/nodes/'.Node::factory()->create()->id, 'display_name']],
    'preset' => [fn (): array => [admin(), 'postJson', '/api/admin/server-presets', 'name']],
    'role' => [fn (): array => [admin(), 'postJson', '/api/admin/admin-roles', 'name']],
    'IP pool' => [fn (): array => [admin(), 'postJson', '/api/admin/address-block-groups', 'name']],
    'ISO' => [fn (): array => [admin(), 'postJson', '/api/admin/isos', 'name']],
    'API token' => [fn (): array => [User::factory()->create(), 'postJson', '/api/client/v1/account/api-keys', 'name']],
    'passkey' => [function () {
        $user = User::factory()->create();
        $passkey = secondFactorPasskey($user);

        return [$user, 'postJson', "/api/client/v1/account/passkeys/{$passkey->id}/rename", 'name'];
    }],
]);

it('refuses a name with a direction control', function (Closure $case) {
    [$actor, $method, $url, $field] = $case();

    $this->actingAs($actor)
        ->withSession(confirmedSession())
        ->{$method}($url, [$field => "web-\u{202E}10"])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field => 'change text direction']);
})->with('names people type');

it('accepts a right-to-left name', function (Closure $case) {
    [$actor, $method, $url, $field] = $case();

    $this->actingAs($actor)
        ->withSession(confirmedSession())
        // Proxmox takes no hostname outside ASCII.
        ->{$method}($url, [$field => $field === 'hostname' ? 'web-2' : 'خادم الويب 2'])
        ->assertJsonMissingValidationErrors($field);
})->with('names people type');

it('keeps a name stored before the rule', function () {
    [, , $server] = createServerModel();
    $server->forceFill(['name' => "web-\u{202E}10"])->save();

    // A change to anything else saves, and the name stays as it was.
    $this->actingAs(admin())
        ->patchJson("/api/admin/servers/{$server->id}", ['external_id' => 'billing-42'])
        ->assertOk();

    expect($server->fresh())
        ->name->toBe("web-\u{202E}10")
        ->external_id->toBe('billing-42');
});

it('refuses a direction control in a role name on update too', function () {
    $role = AdminRole::create(['name' => 'Support desk', 'description' => null, 'permissions' => []]);

    $this->actingAs(admin())
        ->putJson("/api/admin/admin-roles/{$role->uuid}", [
            'name' => "Support \u{202E}desk",
            'description' => null,
            'permissions' => [],
        ])
        ->assertJsonValidationErrors(['name' => 'change text direction']);
});

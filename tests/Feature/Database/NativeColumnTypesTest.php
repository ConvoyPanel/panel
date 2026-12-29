<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;

/*
 * Server, user, backup and ISO uuids are Postgres `uuid`s and the audit log's IP an `inet`. Those
 * types answer text of the wrong shape with an error, so every lookup has to check the shape first.
 */

it('answers 404, not 500, for a route value that isn\'t a uuid', function (string $path): void {
    [$user, , $server] = createServerModel();

    $this->actingAs(admin())
        ->deleteJson(str_replace('{server}', $server->uuid, $path))
        ->assertNotFound();
})->with([
    'a server\'s backup' => '/api/admin/servers/{server}/backups/not-a-uuid',
    'a storage backup' => '/api/admin/backups/not-a-uuid',
]);

it('answers 404 for a server named by something that is none of its keys', function (string $value): void {
    $this->actingAs(admin())->getJson("/api/admin/servers/{$value}")->assertNotFound();
})->with([
    'not a uuid' => 'not-a-uuid-at-all',
    'a number too large for an id' => '123456789012345678901234',
]);

it('answers 404, not 500, for an ID that isn\'t a number', function (string $path): void {
    $this->actingAs(admin())->getJson($path)->assertNotFound();
})->with([
    'a user' => '/api/admin/users/not-a-number',
    'a node' => '/api/admin/nodes/not-a-node',
    'a pool' => '/api/admin/address-block-groups/abc',
    'a number too large for an id' => '/api/admin/users/123456789012345678901234',
]);

it('still finds a server by short uuid, uuid or id, in any case', function (): void {
    [, , $server] = createServerModel();

    foreach ([$server->uuid_short, strtoupper($server->uuid_short), $server->uuid, strtoupper($server->uuid), (string) $server->id] as $value) {
        $this->actingAs(admin())
            ->getJson("/api/admin/servers/{$value}")
            ->assertOk()
            ->assertJsonPath('data.id', $server->id);
    }
});

it('searches servers by part of the uuid', function (): void {
    [, , $server] = createServerModel();

    $this->actingAs(admin())
        ->getJson('/api/admin/servers?filter[*]='.strtoupper(substr($server->uuid, 9, 9)))
        ->assertOk()
        ->assertJsonPath('data.0.id', $server->id);
});

it('keeps the audit log\'s IP as an address, in one form', function (): void {
    $log = AuditLog::query()->forceCreate([
        'event' => AuditEvent::ADMIN_USER_CREATED,
        'ip' => '2001:DB8:0:0::1',
        'properties' => [],
    ]);

    expect(DB::table('audit_logs')->where('id', $log->id)->value('ip'))->toBe('2001:db8::1');
});

it('stops the migration, naming them, when a row holds a uuid that isn\'t one', function (): void {
    $migration = require database_path('migrations/2026_12_11_000004_store_uuids_and_audit_ips_natively.php');
    [$user] = createServerModel();

    $migration->down();
    DB::table('users')->where('id', $user->id)->update(['uuid' => 'not-a-uuid']);

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, "users.uuid {$user->id} (\"not-a-uuid\")");
});

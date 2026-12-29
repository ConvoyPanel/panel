<?php

use App\Enums\Webhook\WebhookDeliveryStatus;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AdminRole;
use App\Models\AnchorEnrollmentKey;
use App\Models\Backup;
use App\Models\BackupPolicy;
use App\Models\BackupSchedule;
use App\Models\Cluster;
use App\Models\FirewallPolicy;
use App\Models\ImageUpload;
use App\Models\ISO;
use App\Models\NetworkInterface;
use App\Models\PortForward;
use App\Models\Provisioner;
use App\Models\Relay;
use App\Models\ServerDisk;
use App\Models\ServerPreset;
use App\Models\SessionRecord;
use App\Models\User;
use App\Models\Vlan;
use App\Models\Webhook;
use App\Services\Api\CreateAccountTokenService;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
 * Sends every write there is with an API token, once with nothing and once with a field that
 * doesn't exist. It may be refused in any way but a 500, which is a bug of ours whatever was sent.
 */

/** @return list<RoutingRoute> */
function writeRoutes(string $prefix): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => Str::startsWith($route->uri(), $prefix.'/'))
        ->reject(fn (RoutingRoute $route): bool => in_array('GET', $route->methods(), true))
        ->values()
        ->all();
}

/**
 * @param  array<string, mixed>  $records  the value of each route parameter, by its name
 * @return list<string>
 */
function writeProblems(string $prefix, array $records): array
{
    $problems = [];

    foreach (writeRoutes($prefix) as $route) {
        $method = $route->methods()[0];
        $url = preg_replace_callback(
            '/\{(\w+)\??}/',
            fn (array $match): string => (string) $records[Str::camel($match[1])],
            str_replace('isos/uploads/{image_upload}', 'isos/uploads/{iso_upload}', $route->uri()),
        );

        foreach ([[], ['no_such_field' => 1]] as $body) {
            DB::beginTransaction();
            auth()->forgetGuards();

            $response = test()->json($method, '/'.$url, $body);
            $status = $response->status();

            // The others mean that a record above is missing, and the request got nowhere.
            if (in_array($status, [500, 401, 404, 405, 429], true)) {
                $problems[] = "{$method} {$route->uri()} ".json_encode($body)." answered {$status}: "
                    .($response->exception?->getMessage() ?? $response->content());
            }

            DB::rollBack();
        }
    }

    return $problems;
}

beforeEach(function () {
    $this->withoutMiddleware(ThrottleRequests::class);
    // The node is offline, so nothing here changes one.
    Http::fake(fn (): never => throw new ConnectionException('node down'));

    [$this->owner, $node, $server] = createServerModel();
    $cluster = Cluster::factory()->create();
    $bridge = NetworkInterface::factory()->for($node)->create(['is_vlan_aware' => true]);
    $server->update(['network_interface_id' => $bridge->id]);
    $block = AddressBlock::factory()->create(['base_ip' => '203.0.113.0', 'gateway' => '203.0.113.1', 'prefix_length_from' => 28]);
    $block->addressBlockGroup->networkInterfaces()->attach($bridge);
    $image = installableImage();
    $webhook = Webhook::create(['url' => 'https://hooks.example.test', 'events' => ['*'], 'secret' => Webhook::generateSecret()]);
    $guest = User::factory()->create();

    $this->records = [
        'server' => $server->uuid,
        'node' => $node->id,
        'cluster' => $cluster->id,
        'storage' => $server->storage_id,
        'networkInterface' => $bridge->id,
        'vlan' => Vlan::factory()->for($bridge)->create()->id,
        'addressBlockGroup' => $block->address_block_group_id,
        'addressBlock' => $block->id,
        'address' => Address::factory()->for($block, 'addressBlock')->create(['ip' => '203.0.113.5', 'server_id' => $server->id, 'state' => 'assigned'])->id,
        'backup' => Backup::factory()->for($server)->create()->uuid,
        'backupPolicy' => BackupPolicy::factory()->create()->uuid,
        'backupSchedule' => BackupSchedule::factory()->for($server)->create()->uuid,
        'firewallPolicy' => FirewallPolicy::factory()->create()->uuid,
        'disk' => ServerDisk::factory()->for($server)->create(['is_primary' => false, 'disk_index' => 1, 'interface' => 'scsi1', 'storage_id' => $server->storage_id])->id,
        'drive' => 'ide2',
        'position' => 0,
        'portForward' => PortForward::create(['server_id' => $server->id, 'protocol' => 'tcp', 'public_port' => 20000, 'private_port' => 22])->id,
        'subuser' => $server->subusers()->create(['user_id' => $guest->id, 'permissions' => []])->getRouteKey(),
        'vmid' => 4242,
        'imageGroup' => $image->group->uuid,
        'imageDefinition' => $image->uuid,
        'imageVersion' => $image->latestVersion()->uuid,
        'imageUpload' => ImageUpload::create(['file_name' => 'disk.qcow2', 'format' => 'qcow2', 'expected_size' => 10])->uuid,
        'isoUpload' => ImageUpload::create(['file_name' => 'debian.iso', 'format' => 'iso', 'expected_size' => 10])->uuid,
        'iso' => ISO::factory()->create()->uuid,
        'provisioner' => Provisioner::factory()->create()->uuid,
        'relay' => Relay::factory()->create()->id,
        'serverPreset' => ServerPreset::factory()->create()->uuid,
        'adminRole' => AdminRole::create(['name' => 'Helpers', 'permissions' => []])->getRouteKey(),
        'enrollmentKey' => AnchorEnrollmentKey::factory()->create()->id,
        'webhook' => $webhook->uuid,
        'delivery' => $webhook->deliveries()->create(['event' => 'webhook.ping', 'payload' => [], 'status' => WebhookDeliveryStatus::PENDING])->uuid,
        'user' => $this->owner->id,
        'apiKey' => app(CreateAccountTokenService::class)->handle($this->owner, 'mine')->accessToken->getKey(),
        'sshKey' => $this->owner->sshKeys()->create(['name' => 'laptop', 'public_key' => 'ssh-ed25519 AAAA laptop'])->id,
        'passkey' => secondFactorPasskey($this->owner)->id,
        'oauthConnection' => $this->owner->oauthConnections()->create(['provider' => 'google', 'provider_id' => '1001'])->id,
        'sessionRecord' => SessionRecord::create(['session_id' => 'abc', 'user_id' => $this->owner->id, 'last_active_at' => now()])->id,
    ];
});

it('never answers a write of the application API with a 500', function () {
    $token = app(CreateApplicationTokenService::class)->handle(admin(), 'walk');
    $this->withToken($token->plainTextToken);

    expect(writeRoutes('api/application/v1'))->not->toBeEmpty()
        ->and(writeProblems('api/application/v1', [...$this->records, 'token' => $token->accessToken->getKey()]))->toBe([]);
});

it('never answers a write of the client API with a 500', function () {
    $this->withToken(app(CreateAccountTokenService::class)->handle($this->owner, 'walk')->plainTextToken);

    expect(writeRoutes('api/client/v1'))->not->toBeEmpty()
        ->and(writeProblems('api/client/v1', $this->records))->toBe([]);
});

<?php

use App\Enums\Network\AddressState;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\ServerLifecycle;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\Deployment;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

require_once __DIR__.'/../../../docs/examples/convoy-billing.php';

/*
 * The module people copy from the docs, run against the API it was written for. Its requests go to
 * a real web server on this machine, and what arrived there is what the panel gets here.
 */

/** Where the requests go. It says what it received, or answers with the status in front of the path. */
function billingServer(): string
{
    if (isset($GLOBALS['billingServer'])) {
        return $GLOBALS['billingServer']['url'];
    }

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);

    $process = proc_open(
        [PHP_BINARY, '-S', $address, __DIR__.'/../../Fixtures/billing-server.php'],
        [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
    );

    // Not retry(), whose waiting is faked here.
    for ($tries = 0; $tries < 100 && ! $connection = @stream_socket_client("tcp://{$address}"); $tries++) {
        usleep(50_000);
    }

    fclose($connection);
    $GLOBALS['billingServer'] = ['url' => "http://{$address}", 'process' => $process];

    return "http://{$address}";
}

afterAll(function () {
    if (isset($GLOBALS['billingServer'])) {
        proc_terminate($GLOBALS['billingServer']['process']);
        unset($GLOBALS['billingServer']);
    }
});

/** @param  list<array{int, array<string, string>, ?array}>  $before  Answers to give before the panel's own. */
function billingModule(string $token, array $before = []): ConvoyBilling
{
    return new class($token, $before) extends ConvoyBilling
    {
        /** @var list<int> */
        public array $waited = [];

        public function __construct(string $token, private array $before)
        {
            parent::__construct(billingServer(), $token);
        }

        protected function send(string $method, string $path, ?array $body, string $key): array
        {
            if ($answer = array_shift($this->before)) {
                return $answer;
            }

            [$status, , $sent] = parent::send($method, $path, $body, $key);
            expect($status)->toBe(200)->and($sent['method'])->toBe($method);

            $response = test()->call($sent['method'], $sent['uri'], server: $sent['headers'], content: $sent['body']);

            return [
                $response->status(),
                array_map(fn (array $values): string => (string) $values[0], $response->headers->all()),
                json_decode((string) $response->getContent(), true),
            ];
        }

        protected function wait(int $seconds): void
        {
            $this->waited[] = $seconds;
        }
    };
}

beforeEach(function () {
    Http::fake([
        '*/api2/json/cluster/nextid*' => Http::response(['data' => 12345]),
        '*/api2/json/cluster/resources*' => Http::response(['data' => []]),
        '*/api2/json/nodes/*/storage' => Http::response(['data' => []]),
        '*/status/current' => Http::response(['data' => ['status' => 'stopped', 'cpu' => 0, 'maxmem' => 1, 'mem' => 0, 'uptime' => 0]]),
        '*/firewall/*' => Http::response(['data' => []]),
        '*/config*' => Http::response(serverConfigFixture(['ciuser' => 'debian'])),
        '*/pending' => Http::response(['data' => []]),
        '*' => Http::response(['data' => 'dummy-upid']),
    ]);
    Bus::fake();
    Sleep::fake();

    $this->token = app(CreateApplicationTokenService::class)->handle(
        User::factory()->create(['is_root_admin' => true]),
        'billing',
        ['servers:*', 'users:*'],
    )->plainTextToken;

    $node = Node::factory()->create(['tags' => ['fra']]);
    $node->storages()->attach(Storage::factory()->create());
    $interface = NetworkInterface::factory()->for($node)->create();
    $block = AddressBlock::factory()->create(['base_ip' => '203.0.113.0', 'gateway' => '203.0.113.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    $block->addressBlockGroup->networkInterfaces()->attach($interface);
    Address::factory()->for($block, 'addressBlock')->create(['ip' => '203.0.113.50']);

    $this->plan = [
        'cores' => 2,
        'memory_gib' => 4,
        'disk_gib' => 80,
        'traffic_tb' => 20,
        'backups' => 3,
        'node_tags' => ['fra'],
        'image' => installableImage()->uuid,
    ];
});

it('takes a service from order to cancellation', function () {
    $convoy = billingModule($this->token);

    $user = $convoy->customer('customer-7', 'Ada Lovelace', 'ada@customer.test', $invite);
    expect($invite)->toContain('/auth/')
        ->and($convoy->customer('customer-7', 'Ada Lovelace', 'ada@customer.test')['id'])->toBe($user['id'])
        ->and($convoy->signInLink($user['id'], '/account'))->toContain('redirect=');

    $server = $convoy->create('service-42', $user['id'], 'web-1.example.com', $this->plan, 'Correct-Horse-9');
    expect($convoy->create('service-42', $user['id'], 'web-1.example.com', $this->plan, 'Correct-Horse-9')['uuid'])->toBe($server['uuid'])
        ->and(Server::query()->sole()->only(['cpu', 'memory', 'disk', 'bandwidth_limit']))
        ->toBe(['cpu' => 2, 'memory' => 4 * 1024 ** 3, 'disk' => 80 * 1024 ** 3, 'bandwidth_limit' => 20 * 1000 ** 4])
        ->and($convoy->installation($server['uuid']))->toBeNull();

    Server::query()->update(['lifecycle' => 'ready', 'bandwidth_usage' => 512, 'smbios_uuid' => FIXTURE_GUEST_UUID]);
    Deployment::query()->update(['status' => DeploymentStatus::COMPLETED]);

    expect($convoy->installation($server['uuid']))->toBe('completed')
        ->and($convoy->access($server['uuid']))->toBe(['addresses' => ['203.0.113.50'], 'username' => 'debian'])
        ->and(iterator_to_array($convoy->usage()))->toBe(['service-42' => ['used' => 512, 'limit' => 20 * 1000 ** 4]]);

    $convoy->suspend($server['uuid'], 'Invoice 1042 is unpaid.');
    expect($convoy->server('service-42')['suspended_at'])->not->toBeNull();
    $convoy->unsuspend($server['uuid']);
    expect($convoy->server('service-42')['suspended_at'])->toBeNull();

    $convoy->changePlan($server['uuid'], [...$this->plan, 'cores' => 4, 'traffic_tb' => null]);
    expect($convoy->server('service-42'))->limits->toMatchArray(['cpu' => 4, 'bandwidth' => -1]);

    // Half a TB is a float in PHP, and a whole number of bytes.
    $convoy->changePlan($server['uuid'], [...$this->plan, 'memory_gib' => 1.5, 'traffic_tb' => 0.5]);
    expect($convoy->server('service-42'))->limits->toMatchArray(['memory' => 1536 * 1024 ** 2, 'bandwidth' => 500 * 1000 ** 3]);

    expect($convoy->terminate('service-42'))->toBeFalse()
        ->and($convoy->server('service-42')['lifecycle'])->toBe('deleting')
        // Asked again while the deletion runs, it waits instead of sending another.
        ->and($convoy->terminate('service-42'))->toBeFalse();

    Server::query()->delete();
    Address::query()->update(['server_id' => null, 'state' => AddressState::Available]);
    expect($convoy->terminate('service-42'))->toBeTrue()
        // A service that is created again gets a server, not the answer about the deleted one.
        ->and($convoy->create('service-42', $user['id'], 'web-1.example.com', $this->plan, 'Correct-Horse-9')['uuid'])
        ->not->toBe($server['uuid']);
});

it('never takes the server of another service for its own', function () {
    [, , $theirs] = createServerModel();
    $theirs->update(['external_id' => 'b']);
    $convoy = billingModule($this->token);

    expect($convoy->server('a,b'))->toBeNull()
        ->and($convoy->terminate('a,b'))->toBeTrue()
        ->and($theirs->fresh()->lifecycle)->not->toBe(ServerLifecycle::DELETING);

    // Whatever else the panel returns, nothing is done to it.
    $other = [200, [], ['data' => [['uuid' => $theirs->uuid, 'external_id' => 'b', 'lifecycle' => 'ready']]]];
    expect(fn (): bool => billingModule($this->token, [$other])->terminate('a,b'))->toThrow(ConvoyError::class, 'returned b')
        ->and($theirs->fresh()->lifecycle)->not->toBe(ServerLifecycle::DELETING);
});

it('links an account the panel already has, unless it is another customer\'s', function () {
    $existing = User::factory()->create(['email' => 'ada@customer.test']);
    $convoy = billingModule($this->token);

    expect($convoy->customer('customer-7', 'Ada', 'Ada@customer.test')['id'])->toBe($existing->id)
        ->and($existing->fresh()->external_id)->toBe('customer-7')
        ->and(fn (): array => $convoy->customer('customer-8', 'Ada', 'ada@customer.test'))->toThrow(ConvoyError::class);
});

it('tries again when the panel says to, and says why it gave up', function () {
    $user = User::factory()->create(['external_id' => 'customer-7']);
    $busy = [409, [], ['message' => 'Busy.', 'code' => 'server_locked']];

    $convoy = billingModule($this->token, [[0, [], null], [429, ['retry-after' => '7'], null], $busy]);
    expect($convoy->customer('customer-7', 'Ada', $user->email)['id'])->toBe($user->id)
        ->and($convoy->waited)->toBe([2, 7, 8]);

    expect(fn (): ?array => billingModule($this->token, array_fill(0, 5, $busy))->server('service-42'))
        ->toThrow(fn (ConvoyError $error) => expect($error->error)->toBe('server_locked')->and($error->status)->toBe(409));

    expect(fn (): array => billingModule($this->token)->create('service-42', $user->id, 'web-1.example.com', $this->plan, 'weak'))
        ->toThrow(fn (ConvoyError $error) => expect($error->fields)->toHaveKey('account_password'));
});

it('reads the status, headers and body of an answer', function () {
    $convoy = fn (string $url): object => new class($url, 'secret') extends ConvoyBilling
    {
        public array $waited = [];

        protected function wait(int $seconds): void
        {
            $this->waited[] = $seconds;
        }
    };

    $busy = $convoy(billingServer().'/429');
    expect(fn () => $busy->server('service-42'))
        ->toThrow(fn (ConvoyError $error) => expect($error->status)->toBe(429)->and($error->error)->toBe('rate_limited')->and($error->getMessage())->toBe('Slow down.'))
        ->and($busy->waited)->toBe([7, 7, 7, 7]);

    // An address that isn't the panel's, and one where nothing listens.
    expect(fn () => $convoy(billingServer().'/200/')->terminate('service-42'))->toThrow(ConvoyError::class, 'without JSON')
        ->and(fn () => $convoy('http://127.0.0.1:1')->terminate('service-42'))->toThrow(ConvoyError::class, 'connect');
});

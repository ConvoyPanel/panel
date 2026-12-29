<?php

namespace Tests\Support;

use App\Support\ByteUnit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A stopped guest on a fake Proxmox node that keeps its config and firewall between calls, and
 * does to them what Proxmox VE 9.3 does on a restore: the backup's disks replace the ones in
 * their slots, the others become `unused`, and the backup's config and firewall take over.
 */
class FakeGuest
{
    /** @var array<string, mixed> */
    public array $config;

    /** @var array{rules: list<array<string, mixed>>, aliases: list<array<string, mixed>>, options: array<string, mixed>} */
    public array $firewall = ['rules' => [], 'aliases' => [], 'options' => []];

    /** The cluster's security groups, by name. @var array<string, array{comment: string, rules: list<array<string, mixed>>}> */
    public array $groups = [];

    /** Volumes Proxmox deleted. @var list<string> */
    public array $deleted = [];

    /** What was asked of the guest, in order. @var list<string> */
    public array $calls = [];

    /** @var array<string, mixed> */
    public array $backup;

    /** @var array{rules: list<array<string, mixed>>, aliases: list<array<string, mixed>>, options: array<string, mixed>} */
    public array $backupFirewall = ['rules' => [], 'aliases' => [], 'options' => []];

    /** Free space on the storage, in bytes. */
    public int $free = 1000 * 1024 ** 3;

    private int $restores = 0;

    /** How the restore task ends. */
    public string $restoreExit = 'OK';

    /** Whether the node has the guest. A restore makes one. */
    public bool $exists = true;

    public bool $isRunning = false;

    /** Whether Proxmox paused it because its storage is full. */
    public bool $isPaused = false;

    /** Whether the guest does what it's asked to when it is asked to shut down. */
    public bool $shutsDown = true;

    /** What a shutdown that didn't work ended with, or null while it goes on. */
    public ?string $shutdownExit = null;

    /** Whether Proxmox starts a restore though its answer never arrives. Null when it answers. */
    public ?bool $startsUnanswered = null;

    /** Whether the node answers nothing at all. */
    public bool $isAway = false;

    /** The restores Proxmox started, as it lists them. @var list<array<string, mixed>> */
    public array $tasks = [];

    /** Calls to refuse, as `METHOD path-suffix` => message. @var array<string, string> */
    public array $refuse = [];

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $backup
     */
    public function __construct(array $config, array $backup)
    {
        $base = [
            'cores' => 2,
            'memory' => '2048',
            'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr0,firewall=1',
            'serial0' => 'socket',
            'smbios1' => 'uuid=11fe2c20-4b5e-48b5-bc59-83a7ce139fbd',
            'boot' => 'order=scsi0',
        ];

        $this->config = [...$base, ...$config];
        $this->backup = [...$base, ...$backup];
    }

    public function fake(): static
    {
        Http::fake(fn (Request $request) => $this->answer($request));

        return $this;
    }

    private function answer(Request $request)
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $call = $request->method().' '.$path;

        if ($this->isAway) {
            throw new ConnectionException('cURL error 7: Failed to connect');
        }

        foreach ($this->refuse as $match => $message) {
            [$method, $suffix] = explode(' ', $match, 2);

            if ($request->method() === $method && str_ends_with($path, $suffix)) {
                return Http::response(['data' => null, 'message' => $message], 500);
            }
        }

        if (! $this->exists && str_contains($path, '/qemu/')) {
            return Http::response(['data' => null, 'message' => "Configuration file 'nodes/pve/qemu-server/100.conf' does not exist\n"], 500);
        }

        if ($request->method() !== 'GET') {
            $this->calls[] = $request->method().' '.Str::afterLast(preg_replace('#/qemu/\d+#', '/guest', $path), '/guest/');
        }

        if ($this->startsUnanswered !== null && $request->method() === 'POST' && str_ends_with($path, '/qemu')) {
            if ($this->startsUnanswered) {
                $this->restore();
            }

            throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received');
        }

        if (preg_match('#/storage/[^/]+/content$#', $path) === 1) {
            return backupListing()($request);
        }

        $data = match (true) {
            str_ends_with($path, '/status/current') => [
                ...json_decode((string) file_get_contents(base_path('tests/Fixtures/Repositories/Server/GetStoppedServerStatusData.json')), true)['data'],
                'status' => $this->isRunning ? 'running' : 'stopped',
                ...($this->isPaused ? ['qmpstatus' => 'io-error'] : []),
            ],
            str_ends_with($path, '/status/shutdown') => $this->power(! $this->shutsDown, 'shutdown'),
            str_ends_with($path, '/status/stop') => $this->power(false, 'stop'),
            str_ends_with($path, '/status/start') => $this->power(true, 'start'),
            str_ends_with($path, '/vzdump/extractconfig') => $this->archivedConfig(),
            (bool) preg_match('#/tasks/[^/]+/status$#', $path) => taskStatusFixture(match (true) {
                str_contains(rawurldecode($path), ':restore:') => ['exitstatus' => $this->restoreExit],
                str_contains(rawurldecode($path), ':shutdown:') && $this->isRunning => [
                    'status' => $this->shutdownExit === null ? 'running' : 'stopped',
                    'exitstatus' => $this->shutdownExit,
                ],
                default => ['exitstatus' => 'OK'],
            })['data'],
            (bool) preg_match('#/tasks/[^/]+/log$#', $path) => [],
            str_ends_with($path, '/tasks') => $this->tasks,
            (bool) preg_match('#/qemu$#', $path) => $this->restore(),
            (bool) preg_match('#/nodes/[^/]+/storage$#', $path) => [self::storage($this->free)],
            str_ends_with($path, '/config') => $request->method() === 'GET' ? [...$this->config, 'digest' => 'abc'] : $this->configure($request->data()),
            str_ends_with($path, '/resize') => $this->resize($request['disk'], $request['size']),
            str_ends_with($path, '/firewall/options') => $request->method() === 'GET' ? [...$this->firewall['options'], 'digest' => 'abc'] : $this->setOptions($request->data()),
            (bool) preg_match('#/firewall/rules(?:/(\d+))?$#', $path, $rule) => $this->rules($request, isset($rule[1]) ? (int) $rule[1] : null),
            (bool) preg_match('#/firewall/aliases(?:/(.+))?$#', $path, $alias) => $this->aliases($request, $alias[1] ?? null),
            (bool) preg_match('#/cluster/firewall/groups(?:/([^/]+))?(?:/(\d+))?$#', $path, $group) => $this->securityGroups($request, $group[1] ?? null, isset($group[2]) ? (int) $group[2] : null),
            str_contains($path, '/firewall/ipset') => $request->method() === 'GET' ? [] : null,
            default => null,
        };

        return Http::response(['data' => $data]);
    }

    /** @return array<string, mixed> */
    public static function storage(int $free): array
    {
        return [
            'storage' => 'local-lvm', 'type' => 'lvmthin', 'content' => 'images', 'enabled' => 1, 'active' => 1,
            'shared' => 0, 'total' => 2 * $free, 'used' => $free, 'avail' => $free,
        ];
    }

    /** @return array<string, string> */
    public function disks(): array
    {
        return array_filter($this->config, fn (string $key): bool => preg_match('/^(scsi|virtio|sata|ide|unused)\d+$/', $key) === 1, ARRAY_FILTER_USE_KEY);
    }

    private function archivedConfig(): string
    {
        $lines = [];

        foreach ($this->backup as $key => $value) {
            $lines[] = "{$key}: {$value}";
        }

        foreach ($this->backup as $key => $value) {
            if (preg_match('/^(scsi|virtio|sata|ide)\d+$/', $key) === 1 && ! str_contains($value, 'media=cdrom') && ! str_contains($value, 'backup=0')) {
                $lines[] = "#qmdump#map:{$key}:drive-{$key}:".explode(':', $value)[0].':raw:';
            }
        }

        return implode("\n", $lines)."\n";
    }

    private function power(bool $isRunning, string $task): string
    {
        $this->isRunning = $isRunning;

        return "UPID:node:{$task}:1";
    }

    private function restore(): string
    {
        $current = $this->exists ? array_filter($this->disks(), fn (string $value): bool => ! str_contains($value, 'media=cdrom')) : [];
        $restored = array_filter($this->backup, fn (string $key): bool => preg_match('/^(scsi|virtio|sata|ide)\d+$/', $key) === 1, ARRAY_FILTER_USE_KEY);

        $this->config = $this->backup;
        $this->exists = true;
        $unused = 0;

        foreach ($current as $slot => $value) {
            $volume = explode(',', $value)[0];

            if (isset($restored[$slot])) {
                $this->deleted[] = $volume;
            } else {
                $this->config['unused'.$unused++] = $volume;
            }
        }

        $this->firewall = $this->backupFirewall;

        $upid = 'UPID:node:restore:'.++$this->restores;
        $this->tasks[] = [
            'upid' => $upid, 'node' => 'node', 'pid' => 1, 'pstart' => 1, 'starttime' => now()->timestamp,
            'type' => 'qmrestore', 'id' => '100', 'user' => 'root@pam', 'status' => 'running',
        ];

        return $upid;
    }

    /** @param  array<string, mixed>  $payload */
    private function configure(array $payload): string
    {
        unset($payload['digest']);

        foreach (array_filter(explode(',', $payload['delete'] ?? '')) as $key) {
            $volume = explode(',', $this->config[$key])[0];
            unset($this->config[$key]);

            if (str_starts_with($key, 'unused')) {
                $this->deleted[] = $volume;
            } else {
                $this->unuse($volume);
            }
        }

        unset($payload['delete']);

        foreach ($payload as $key => $value) {
            $this->config[$key] = $value;

            foreach ($this->config as $other => $volume) {
                if (str_starts_with($other, 'unused') && $volume === explode(',', (string) $value)[0]) {
                    unset($this->config[$other]);
                }
            }
        }

        return 'UPID:node:configure';
    }

    private function unuse(string $volume): void
    {
        for ($i = 0; isset($this->config["unused{$i}"]); $i++);

        $this->config["unused{$i}"] = $volume;
    }

    private function resize(string $slot, string $size): string
    {
        $gib = intdiv((int) ByteUnit::parseSize($size), 1024 ** 3);
        $this->config[$slot] = preg_replace('/size=[^,]+/', "size={$gib}G", $this->config[$slot]);

        return 'UPID:node:resize';
    }

    /** @param  array<string, mixed>  $payload */
    private function setOptions(array $payload): null
    {
        foreach (array_filter(explode(',', $payload['delete'] ?? '')) as $key) {
            unset($this->firewall['options'][$key]);
        }

        unset($payload['delete']);

        foreach ($payload as $key => $value) {
            $this->firewall['options'][$key] = is_bool($value) ? (int) $value : $value;
        }

        return null;
    }

    private function rules(Request $request, ?int $position): ?array
    {
        if ($request->method() === 'GET') {
            return array_map(fn (array $rule, int $pos): array => [...$rule, 'pos' => $pos, 'digest' => 'abc'], $this->firewall['rules'], array_keys($this->firewall['rules']));
        }

        if ($request->method() === 'POST') {
            array_unshift($this->firewall['rules'], $request->data());
        } elseif ($request->method() === 'DELETE') {
            array_splice($this->firewall['rules'], (int) $position, 1);
        } elseif ($request->method() === 'PUT' && isset($request['moveto'])) {
            // `moveto` counts the slots before the rule is taken out.
            $to = (int) $request['moveto'];
            $moved = array_splice($this->firewall['rules'], (int) $position, 1);
            array_splice($this->firewall['rules'], $to > $position ? $to - 1 : $to, 0, $moved);
        } elseif ($request->method() === 'PUT') {
            $cleared = array_flip(array_filter(explode(',', $request['delete'] ?? '')));
            $this->firewall['rules'][$position] = Arr::except(
                [...array_diff_key($this->firewall['rules'][$position], $cleared), ...$request->data()],
                ['delete', 'digest'],
            );
        }

        return null;
    }

    private function securityGroups(Request $request, ?string $name, ?int $position): ?array
    {
        if ($name === null && $request->method() === 'GET') {
            return array_map(fn (string $name, array $group): array => ['group' => $name, 'comment' => $group['comment']], array_keys($this->groups), $this->groups);
        }

        if ($name === null) {
            $this->groups[$request['group']] = ['comment' => $request['comment'] ?? '', 'rules' => []];
        } elseif ($request->method() === 'GET') {
            return array_map(fn (array $rule, int $pos): array => [...$rule, 'pos' => $pos], $this->groups[$name]['rules'], array_keys($this->groups[$name]['rules']));
        } elseif ($request->method() === 'POST') {
            array_unshift($this->groups[$name]['rules'], $request->data());
        } elseif ($position !== null) {
            array_splice($this->groups[$name]['rules'], $position, 1);
        } else {
            unset($this->groups[$name]);
        }

        return null;
    }

    private function aliases(Request $request, ?string $name): ?array
    {
        if ($request->method() === 'GET') {
            return $this->firewall['aliases'];
        }

        if ($request->method() === 'POST') {
            $this->firewall['aliases'][] = $request->data();
        } elseif ($request->method() === 'DELETE') {
            $this->firewall['aliases'] = array_values(array_filter($this->firewall['aliases'], fn (array $alias): bool => $alias['name'] !== $name));
        }

        return null;
    }
}

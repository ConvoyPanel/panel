<?php

namespace App\Services\Servers;

use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxFirewallClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;

/**
 * Copies a server's firewall aside and puts it back. A restore writes the backup's
 * `<vmid>.fw` over the current one.
 *
 * IP sets are left out: the only ones a server has are the address filters, which every
 * network sync writes again.
 */
class FirewallSnapshotService
{
    /** The keys Proxmox adds to a rule or its options when it lists them, and refuses back. */
    private const READ_ONLY = ['pos', 'digest', 'ipversion'];

    public function __construct(
        private ProxmoxFirewallClient $client,
        private FirewallRulesetLock $lock,
    ) {}

    /**
     * @return array{rules: list<array<string, mixed>>, aliases: list<array<string, mixed>>, options: array<string, mixed>}
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function capture(Server $server): array
    {
        $this->client->setServer($server);

        $writable = fn (array $entry) => Arr::except($entry, self::READ_ONLY);

        return [
            'rules' => array_map($writable, $this->client->getRawRules()),
            'aliases' => array_map($writable, $this->client->getAliases()),
            'options' => $writable($this->client->getConfiguredOptions()),
        ];
    }

    /**
     * Writes a copy back over whatever the server has now. Safe to repeat, and writes only
     * the parts that differ.
     *
     * @param  array{rules: list<array<string, mixed>>, aliases: list<array<string, mixed>>, options: array<string, mixed>}  $snapshot
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function restore(Server $server, array $snapshot): void
    {
        $this->lock->run($server, fn () => $this->write($server, $snapshot));
    }

    /**
     * @param  array{rules: list<array<string, mixed>>, aliases: list<array<string, mixed>>, options: array<string, mixed>}  $snapshot
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function write(Server $server, array $snapshot): void
    {
        // Compared without regard to key order: the snapshot has been through JSON.
        $current = $this->capture($server);

        // Before the rules, which can name them, and removed after, when none does.
        $names = fn (array $aliases): array => array_column($aliases, null, 'name');
        $saved = $names($snapshot['aliases']);
        $existing = $names($current['aliases']);

        foreach ($saved as $name => $alias) {
            if (isset($existing[$name]) && $existing[$name] == $alias) {
                continue;
            }

            if (isset($existing[$name])) {
                $this->client->deleteAlias($name);
            }

            $this->client->createAlias($alias);
        }

        if ($current['rules'] != $snapshot['rules']) {
            foreach (array_keys(array_reverse($current['rules'], preserve_keys: true)) as $position) {
                $this->client->deleteRule($position);
            }

            // Proxmox puts a new rule first, so the last one goes in first.
            foreach (array_reverse($snapshot['rules']) as $rule) {
                $this->client->createRule($rule);
            }
        }

        foreach (array_diff_key($existing, $saved) as $name => $alias) {
            $this->client->deleteAlias($name);
        }

        if ($current['options'] != $snapshot['options']) {
            $surplus = array_keys(array_diff_key($current['options'], $snapshot['options']));

            $this->client->updateOptions([
                ...$snapshot['options'],
                ...($surplus === [] ? [] : ['delete' => implode(',', $surplus)]),
            ]);
        }
    }
}

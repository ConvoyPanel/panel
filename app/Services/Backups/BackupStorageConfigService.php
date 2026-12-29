<?php

namespace App\Services\Backups;

use App\Exceptions\Proxmox\RequestException;
use App\Models\Storage;
use App\Services\Proxmox\Node\ProxmoxStorageClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * Records what a storage's definition in Proxmox means for the backups on it: where on the
 * network it points to, and which backups Proxmox deletes by itself.
 */
class BackupStorageConfigService
{
    public function __construct(private ProxmoxStorageClient $client) {}

    public function record(Storage $storage): void
    {
        foreach ($storage->nodes()->orderBy('nodes.id')->get() as $node) {
            try {
                $config = $this->client->setNode($node)->getStorageConfig($storage->name);
            } catch (RequestException|ConnectionException) {
                // A definition belongs to the cluster, so any of its nodes will do.
                continue;
            }

            $storage->update([
                'remote_target' => $this->target($config),
                'pve_retention' => $this->retention($config),
            ]);

            return;
        }
    }

    /**
     * What tells two storages with the same backups. Null for one that isn't on the network, or of
     * a type that this can't say it for.
     *
     * @param  array<string, mixed>  $config
     */
    private function target(array $config): ?string
    {
        $server = strtolower((string) ($config['server'] ?? ''));
        // Where Proxmox puts its folders, which can differ between two storages of one share.
        $folders = [$config['subdir'] ?? null, $config['content-dirs'] ?? null];

        $path = match ($config['type'] ?? null) {
            'pbs' => [$server.':'.($config['port'] ?? 8007), $config['datastore'] ?? null, $config['namespace'] ?? null],
            'nfs' => ['nfs:', $server, $config['export'] ?? null, ...$folders],
            'cifs' => ['cifs:', $server, $config['share'] ?? null, ...$folders],
            default => [],
        };

        return $path === [] || $server === '' ? null : implode('/', array_filter(array_map(
            fn (?string $part): string => trim((string) $part, '/'),
            $path,
        )));
    }

    /** @param  array<string, mixed>  $config */
    private function retention(array $config): ?string
    {
        $rules = (string) ($config['prune-backups'] ?? '');

        return $rules === '' || str_contains($rules, 'keep-all') ? null : $rules;
    }
}

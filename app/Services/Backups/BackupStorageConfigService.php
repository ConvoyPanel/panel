<?php

namespace App\Services\Backups;

use App\Exceptions\Proxmox\RequestException;
use App\Models\Storage;
use App\Services\Proxmox\Node\ProxmoxStorageClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * Records what a storage's definition in Proxmox means for the backups on it: which place on a
 * backup server it points to, and which backups Proxmox deletes by itself.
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
                'pbs_target' => $this->target($config),
                'pve_retention' => $this->retention($config),
            ]);

            return;
        }
    }

    /** @param  array<string, mixed>  $config */
    private function target(array $config): ?string
    {
        if (($config['type'] ?? null) !== 'pbs' || ! isset($config['server'], $config['datastore'])) {
            return null;
        }

        return implode('/', array_filter([
            strtolower((string) $config['server']).':'.($config['port'] ?? 8007),
            $config['datastore'],
            $config['namespace'] ?? null,
        ]));
    }

    /** @param  array<string, mixed>  $config */
    private function retention(array $config): ?string
    {
        $rules = (string) ($config['prune-backups'] ?? '');

        return $rules === '' || str_contains($rules, 'keep-all') ? null : $rules;
    }
}

<?php

namespace App\Services\Servers;

use App\Data\Server\ServerHardwareData;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * A built guest's CPU type, start on boot and guest agent, which the image set at build time. A
 * change is written to the guest and kept on the server, which a rebuild applies over the image.
 *
 * Each is one property list in the guest's config. Only the part the operator changes is
 * rewritten: `cpu` and `agent` can carry other options (CPU flags, the agent's fstrim and
 * transport), and those are kept as they are.
 */
class ServerHardwareService
{
    public function __construct(
        private ProxmoxConfigClient $config,
        private PendingRestartService $pendingRestart,
    ) {}

    public function get(Server $server): ServerHardwareData
    {
        $raw = $this->config->setServer($server)->getRawConfig();
        $pending = $this->config->setServer($server)->getPendingConfig();

        return new ServerHardwareData(
            cpuType: $this->head((string) ($raw['cpu'] ?? 'kvm64'), 'cputype') ?? 'kvm64',
            startOnBoot: $this->startsOnBoot($server, $raw),
            qemuAgent: (bool) (int) ($this->head((string) ($raw['agent'] ?? '0'), 'enabled') ?? 0),
            hasPendingChanges: collect($pending)->contains(
                fn (array $row): bool => in_array($row['key'] ?? null, ['cpu', 'agent'], true)
                    && array_key_exists('pending', $row),
            ),
        );
    }

    /**
     * @param  array{cpu_type?: string, start_on_boot?: bool, qemu_agent?: bool}  $changes
     * @return list<string> the settings that changed
     *
     * @throws ValidationException when Proxmox doesn't know the CPU model
     */
    public function update(Server $server, array $changes): array
    {
        $raw = $this->config->setServer($server)->getRawConfig();
        $payload = [];

        if (array_key_exists('cpu_type', $changes)
            && $changes['cpu_type'] !== $this->head((string) ($raw['cpu'] ?? 'kvm64'), 'cputype')) {
            $payload['cpu'] = $this->withHead((string) ($raw['cpu'] ?? ''), 'cputype', $changes['cpu_type']);
        }

        if (array_key_exists('start_on_boot', $changes)
            && $changes['start_on_boot'] !== $this->startsOnBoot($server, $raw)) {
            $payload['onboot'] = $changes['start_on_boot'] ? 1 : 0;
        }

        $agent = (string) ($raw['agent'] ?? '0');
        if (array_key_exists('qemu_agent', $changes)
            && $changes['qemu_agent'] !== (bool) (int) ($this->head($agent, 'enabled') ?? 0)) {
            $payload['agent'] = $this->withHead($agent, 'enabled', $changes['qemu_agent'] ? '1' : '0');
        }

        if ($payload === []) {
            return [];
        }

        $isNetworkPending = $server->isNetworkPending();
        // The VM gets it with its network, so that its node doesn't start it before that.
        $written = $isNetworkPending ? Arr::except($payload, 'onboot') : $payload;

        try {
            if ($written !== []) {
                $this->config->setServer($server)->update($written, $raw['digest'] ?? null);
            }
        } catch (RequestException $e) {
            // Proxmox knows which CPU models exist: the ones built into its QEMU and the node's
            // own custom ones.
            if (isset($payload['cpu']) && preg_match('/cputype|cpu model|\bcpu:/i', $e->reason()) === 1) {
                throw ValidationException::withMessages([
                    'cpu_type' => __('Proxmox refused the CPU model: :reason', ['reason' => $e->reason()]),
                ]);
            }

            throw $e;
        }

        $this->pendingRestart->hardwareChanged($server);

        // Kept on the server too, so a rebuild, which makes the guest again from its image,
        // keeps them.
        $server->update([
            'hardware_overrides' => array_merge($server->hardware_overrides ?? [], $payload),
            ...($isNetworkPending && isset($payload['onboot']) ? [
                'pending_network' => [...$server->pending_network, 'starts_on_boot' => $payload['onboot'] === 1],
            ] : []),
        ]);

        return array_map(fn (string $key): string => match ($key) {
            'cpu' => 'cpu_type',
            'onboot' => 'start_on_boot',
            'agent' => 'qemu_agent',
        }, array_keys($payload));
    }

    /** @param  array<string, mixed>  $raw */
    private function startsOnBoot(Server $server, array $raw): bool
    {
        return $server->pending_network['starts_on_boot'] ?? (bool) (int) ($raw['onboot'] ?? 0);
    }

    /**
     * The leading value of a property list, given bare (`host,flags=+aes`) or by its key
     * (`cputype=host,flags=+aes`). Null when there is none.
     */
    private function head(string $list, string $key): ?string
    {
        foreach (explode(',', $list) as $part) {
            if ($part === '') {
                continue;
            }

            if (! str_contains($part, '=')) {
                return $part;
            }

            [$name, $value] = explode('=', $part, 2);

            if ($name === $key) {
                return $value;
            }
        }

        return null;
    }

    /** The property list with its leading value set, the other options left as they were. */
    private function withHead(string $list, string $key, string $value): string
    {
        $parts = array_values(array_filter(explode(',', $list), fn (string $part): bool => $part !== ''));

        foreach ($parts as $index => $part) {
            if (! str_contains($part, '=') || str_starts_with($part, "{$key}=")) {
                $parts[$index] = str_contains($part, '=') ? "{$key}={$value}" : $value;

                return implode(',', $parts);
            }
        }

        return implode(',', [$value, ...$parts]);
    }
}

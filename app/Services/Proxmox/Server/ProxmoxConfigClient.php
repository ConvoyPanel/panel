<?php

namespace App\Services\Proxmox\Server;

use App\Data\Server\Proxmox\Config\ServerConfigData;
use App\Exceptions\Http\Server\ConfigModifiedException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\Allocation\DiskUpdateFailedException;
use App\Services\Proxmox\ProxmoxClient;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

use function is_string;
use function retry;

class ProxmoxConfigClient extends ProxmoxClient
{
    /** How long to wait for a disk to be allocated or destroyed. */
    private const VOLUME_TASK_SECONDS = 60;

    private const MODIFY_ATTEMPTS = 3;

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getConfig(): ServerConfigData
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/qemu/{server}/config')
            ->json();

        return ServerConfigData::fromRaw($this->getData($response));
    }

    /**
     * The raw PVE config map (unmodeled keys included, e.g. `unused0`). Used
     * when removing a disk: `delete=scsiN` only *detaches* (the volume becomes
     * `unusedN`), so we diff the raw `unused*` keys to find and destroy it.
     *
     * @return array<string, mixed>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getRawConfig(): array
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/qemu/{server}/config')
            ->json();

        return $this->getData($response);
    }

    /**
     * Current *and* pending config values, as `{key, value, pending}` rows.
     *
     * PVE cannot hot-add every device: a write against a running guest lands in
     * the pending set and only becomes `value` at next boot. `/config` shows
     * just the live side, so it is the wrong thing to ask "did that write take
     * effect?" -- it reports the key as still absent.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getPendingConfig(): array
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/qemu/{server}/pending')
            ->json();

        return $this->getData($response);
    }

    /**
     * Update the VM config, and return once Proxmox has written it.
     *
     * This is the synchronous call on purpose. The asynchronous one (`POST`) only
     * queues a task, so a refusal -- the VM is locked, the config changed since it
     * was read -- happens inside that task where nobody sees it, and two writes
     * sent one after the other race for the config lock.
     *
     * Pass the digest captured from getConfig() to make PVE reject the write if the
     * config changed since it was read (optimistic concurrency); a mismatch surfaces
     * as a ConfigModifiedException.
     *
     * Writes that allocate or destroy a volume go through {@see updateVolumes()}.
     *
     * @throws RequestException
     * @throws ConfigModifiedException
     * @throws ConnectionException
     */
    public function update(array $payload = [], ?string $digest = null): void
    {
        $this->send('put', $payload, $digest);
    }

    /**
     * Update the VM config with a change worked out from what it holds now. If anyone else
     * writes the config between the read and the write, both are done again.
     *
     * @param  callable(ServerConfigData): array<string, mixed>  $changes  Returns the keys to
     *                                                                     write, or none to
     *                                                                     leave it alone.
     *
     * @throws RequestException
     * @throws ConfigModifiedException when it keeps changing
     * @throws ConnectionException
     */
    public function modify(callable $changes): void
    {
        retry(self::MODIFY_ATTEMPTS, function () use ($changes) {
            $config = $this->getConfig();
            $payload = $changes($config);

            if ($payload !== []) {
                $this->update($payload, $config->digest);
            }
        }, 200, fn (Throwable $e): bool => $e instanceof ConfigModifiedException);
    }

    /**
     * Update the VM config with a change that allocates, detaches or destroys a
     * volume. The storage can take longer over that than an HTTP request may, so
     * Proxmox does it in a task, and this waits for the task.
     *
     * @return bool false when the task was still running after {@see VOLUME_TASK_SECONDS}
     *
     * @throws DiskUpdateFailedException when the task fails
     * @throws RequestException
     * @throws ConfigModifiedException
     * @throws ConnectionException
     */
    public function updateVolumes(array $payload, ?string $digest = null): bool
    {
        $upid = $this->getData($this->send('post', $payload, $digest));

        if (! is_string($upid) || $upid === '') {
            return true;
        }

        $tasks = app(ProxmoxTaskWatcher::class);
        $task = $tasks->await($this->getNode(), $upid, self::VOLUME_TASK_SECONDS);

        if ($task === null) {
            Log::warning('A disk change is still running on the node.', [
                'server_id' => $this->getServer()->id,
                'upid' => $upid,
            ]);

            return false;
        }

        $reason = $tasks->failureReason($task);

        if ($reason === null) {
            return true;
        }

        throw $this->isConfigModified($reason)
            ? new ConfigModifiedException
            : new DiskUpdateFailedException($reason);
    }

    /**
     * @return array<string, mixed>|string
     *
     * @throws RequestException
     * @throws ConfigModifiedException
     * @throws ConnectionException
     */
    private function send(string $method, array $payload, ?string $digest): array|string
    {
        if ($digest !== null) {
            $payload['digest'] = $digest;
        }

        try {
            return $this->getHttpClientWithParams()
                ->{$method}('/api2/json/nodes/{node}/qemu/{server}/config', $payload)
                ->json() ?? [];
        } catch (RequestException $e) {
            if ($digest !== null && $this->isConfigModified($e->getMessage())) {
                throw new ConfigModifiedException;
            }

            throw $e;
        }
    }

    /**
     * Whether Proxmox refused a write over a digest mismatch. It has worded it as
     * "detected modified configuration - file changed by other user?" and as
     * "checksum mismatch (file change by other user?)".
     */
    private function isConfigModified(string $message): bool
    {
        return Str::contains($message, [
            'changed by other user',
            'change by other user',
            'modified configuration',
        ], ignoreCase: true);
    }
}

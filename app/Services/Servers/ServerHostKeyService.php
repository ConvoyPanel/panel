<?php

namespace App\Services\Servers;

use App\Data\Server\ServerHostKeyData;
use App\Data\Server\ServerHostKeysData;
use App\Enums\Server\HostKeyReadFailure;
use App\Enums\Server\HostKeyType;
use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use App\Support\SshPublicKey;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;

use function array_filter;
use function array_map;
use function array_values;
use function is_string;
use function str_contains;

/**
 * Reads a guest's SSH host keys through the QEMU guest agent, so a customer can check the
 * fingerprint `ssh` shows on the first connection against one that didn't come over the network.
 *
 * The public halves of the keys are kept on the server after each read, so the card still has
 * them while the guest is off. A rebuild or a backup restore clears them.
 */
class ServerHostKeyService
{
    private const LINUX_DIRECTORY = '/etc/ssh/';

    /** Where Windows' OpenSSH server keeps them. */
    private const WINDOWS_DIRECTORY = 'C:\\ProgramData\\ssh\\';

    public function __construct(
        private ProxmoxGuestAgentClient $agent,
        private ServerOsResolver $osResolver,
    ) {}

    /**
     * @throws RequestException when Proxmox fails in a way that says nothing about the guest
     * @throws ConnectionException
     */
    public function read(Server $server): ServerHostKeysData
    {
        $keys = $this->readFromGuest($server);

        if ($keys instanceof HostKeyReadFailure) {
            return new ServerHostKeysData(
                keys: $this->toData($this->stored($server)),
                fetchedAt: $server->host_keys_fetched_at,
                failure: $keys,
            );
        }

        $server->update([
            'host_keys' => array_map(fn (SshPublicKey $key): string => $key->line(), $keys),
            'host_keys_fetched_at' => CarbonImmutable::now(),
        ]);

        return new ServerHostKeysData(
            keys: $this->toData($keys),
            fetchedAt: $server->host_keys_fetched_at,
            failure: null,
        );
    }

    /**
     * @return list<SshPublicKey>|HostKeyReadFailure
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function readFromGuest(Server $server): array|HostKeyReadFailure
    {
        $agent = $this->agent->setServer($server);
        $directory = $this->osResolver->isWindows($server) ? self::WINDOWS_DIRECTORY : self::LINUX_DIRECTORY;
        $keys = [];

        foreach (HostKeyType::cases() as $type) {
            try {
                $content = $agent->fileRead($directory.$type->fileName());
            } catch (GuestAgentUnavailableException $e) {
                return $e->isServerStopped ? HostKeyReadFailure::SERVER_STOPPED : HostKeyReadFailure::AGENT_UNAVAILABLE;
            } catch (RequestException $e) {
                $message = self::proxmoxMessage($e);

                // QEMU's answer to a command left out of the agent's allow list, or put on its
                // block list: "The command guest-file-open has been disabled for this instance".
                if (str_contains($message, 'has been disabled')) {
                    return HostKeyReadFailure::FILE_READS_BLOCKED;
                }

                // PVE gives up on an agent after a few seconds.
                if (str_contains($message, 'got timeout')) {
                    return HostKeyReadFailure::AGENT_UNAVAILABLE;
                }

                // No key of this type: "failed to open file '…': No such file or directory" on
                // Linux, "…: The system cannot find the file specified." on Windows.
                if (str_contains($message, 'failed to open file')) {
                    continue;
                }

                throw $e;
            }

            $key = SshPublicKey::parse($content);

            if ($key?->type === $type) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /** @return list<SshPublicKey> */
    private function stored(Server $server): array
    {
        return array_values(array_filter(array_map(
            fn (string $line) => SshPublicKey::parse($line),
            $server->host_keys ?? [],
        )));
    }

    /**
     * @param  list<SshPublicKey>  $keys
     * @return list<ServerHostKeyData>
     */
    private function toData(array $keys): array
    {
        return array_map(ServerHostKeyData::fromKey(...), $keys);
    }

    private static function proxmoxMessage(RequestException $e): string
    {
        $message = $e->response->json('message');

        return is_string($message) ? $message : $e->getMessage();
    }
}

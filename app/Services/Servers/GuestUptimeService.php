<?php

namespace App\Services\Servers;

use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * What a guest's operating system says of itself: how long it has been up, and its name.
 */
class GuestUptimeService
{
    private const WINDOWS_COMMAND = [
        'powershell.exe', '-NoProfile', '-NonInteractive', '-Command',
        '[long]((Get-Date) - (Get-CimInstance Win32_OperatingSystem).LastBootUpTime).TotalSeconds',
    ];

    public function __construct(
        private ProxmoxGuestAgentClient $agent,
        private GuestCommandRunner $commands,
        private ServerOsResolver $osResolver,
    ) {}

    /**
     * Null when the guest can't be asked: it is off, has no agent, or its agent may neither read
     * files nor run commands, as on some releases of RHEL and its kin.
     */
    public function seconds(Server $server): ?int
    {
        $answer = $this->osResolver->isWindows($server)
            ? $this->commands->run($server, self::WINDOWS_COMMAND)?->outData
            : $this->readUptime($server);

        return preg_match('/^\s*(\d+)/', (string) $answer, $matches) === 1 ? (int) $matches[1] : null;
    }

    /** The guest's name for itself. An agent may say it even when it may not do anything else. */
    public function hostname(Server $server): ?string
    {
        try {
            return $this->agent->setServer($server)->getHostname();
        } catch (GuestAgentUnavailableException|RequestException|ConnectionException) {
            return null;
        }
    }

    private function readUptime(Server $server): ?string
    {
        try {
            return $this->agent->setServer($server)->fileRead('/proc/uptime');
        } catch (RequestException) {
            // The agent of RHEL and its kin reads no files, but on some releases it runs commands.
            return $this->commands->run($server, ['cat', '/proc/uptime'])?->outData;
        } catch (GuestAgentUnavailableException|ConnectionException) {
            return null;
        }
    }
}

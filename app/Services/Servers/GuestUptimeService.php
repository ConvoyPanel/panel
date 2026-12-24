<?php

namespace App\Services\Servers;

use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * How long a guest's operating system has been up, by its own account.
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
     * Null when the guest can't be asked: it is off, has no agent, or its agent may not read
     * files, which is the default on RHEL and its kin.
     */
    public function seconds(Server $server): ?int
    {
        if ($this->osResolver->isWindows($server)) {
            $answer = $this->commands->run($server, self::WINDOWS_COMMAND)?->outData;
        } else {
            try {
                $answer = $this->agent->setServer($server)->fileRead('/proc/uptime');
            } catch (GuestAgentUnavailableException|RequestException|ConnectionException) {
                $answer = null;
            }
        }

        return preg_match('/^\s*(\d+)/', (string) $answer, $matches) === 1 ? (int) $matches[1] : null;
    }
}

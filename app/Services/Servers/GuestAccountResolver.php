<?php

namespace App\Services\Servers;

use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * The account of a Linux guest that cloud-init gives the password and the SSH keys to.
 */
class GuestAccountResolver
{
    /** Default accounts of the systems whose agent may not read files, by `ID` in os-release. */
    private const DEFAULT_ACCOUNTS = [
        'almalinux' => 'almalinux',
        'centos' => 'cloud-user',
        'fedora' => 'fedora',
        'ol' => 'cloud-user',
        'rhel' => 'cloud-user',
        'rocky' => 'rocky',
    ];

    public function __construct(private ProxmoxGuestAgentClient $agent) {}

    /**
     * @param  ?string  $configured  The one set in the VM's cloud-init config.
     * @return ?string Null when none is set and the guest can't say which its default is.
     */
    public function resolve(Server $server, ?string $configured): ?string
    {
        if ($configured !== null && $configured !== '') {
            return $configured;
        }

        $agent = $this->agent->setServer($server);

        try {
            return $this->defaultAccount($agent->fileRead('/etc/cloud/cloud.cfg'));
        } catch (GuestAgentUnavailableException) {
            return null;
        } catch (RequestException|ConnectionException) {
            // The agent answers, but may not read files.
        }

        try {
            return self::DEFAULT_ACCOUNTS[(string) $agent->getOsInfo()->id] ?? null;
        } catch (GuestAgentUnavailableException|RequestException|ConnectionException) {
            return null;
        }
    }

    /** `system_info: default_user: name:` */
    private function defaultAccount(string $config): ?string
    {
        return preg_match('/^(\s*)default_user:[^\n]*\n(?:\1\s+[^\n]*\n|\s*(?:#[^\n]*)?\n)*?\1\s+name:\s*["\']?([\w.-]+)/m', $config, $matches) === 1
            ? $matches[2]
            : null;
    }
}

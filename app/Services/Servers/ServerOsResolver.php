<?php

namespace App\Services\Servers;

use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Images\OsProfiles;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use Illuminate\Http\Client\ConnectionException;

use function is_string;

class ServerOsResolver
{
    public function __construct(private ProxmoxConfigClient $configClient) {}

    /**
     * Whether the server runs Windows.
     *
     * The image it was installed from answers without asking Proxmox. A guest imported without
     * one falls back to the VM's own `ostype`, which is also what PVE goes by when it chooses
     * between hashing `cipassword` and keeping it plain for cloudbase-init. If Proxmox can't be
     * asked, the answer is no, and the caller's next request to it reports the failure.
     */
    public function isWindows(Server $server): bool
    {
        $ostype = $server->imageDefinition?->ostype;

        if ($ostype === null) {
            try {
                $ostype = $this->configClient->setServer($server)->getRawConfig()['ostype'] ?? null;
            } catch (GuestIdentityException|RequestException|ConnectionException) {
                return false;
            }
        }

        return is_string($ostype) && OsProfiles::isWindows($ostype);
    }
}

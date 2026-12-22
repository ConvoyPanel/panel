<?php

namespace App\Services\Servers;

use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

use function implode;

/**
 * Takes SSH keys out of a running guest, through its QEMU guest agent.
 */
class GuestAuthorizedKeysService
{
    private const STATUS_POLLS = 10;

    /**
     * Reads the keys from its input, one per line, and drops the lines that hold one of them.
     * Every account's file is looked at: cloud-init gives a key to the account it sets up and to
     * root as well, and which account that is depends on the image. Nothing else is touched.
     */
    private const SCRIPT = <<<'SH'
        keys=$(mktemp) || exit 1
        trap 'rm -f "$keys"' EXIT
        cat > "$keys"
        [ -s "$keys" ] || exit 1
        for file in /root/.ssh/authorized_keys /home/*/.ssh/authorized_keys; do
            [ -f "$file" ] && [ ! -L "$file" ] || continue
            grep -qFf "$keys" "$file" || continue
            rest=$(grep -vFf "$keys" "$file")
            [ $? -le 1 ] || exit 1
            printf '%s\n' "$rest" > "$file" || exit 1
        done
        SH;

    public function __construct(
        private ProxmoxGuestAgentClient $agent,
        private ServerOsResolver $osResolver,
    ) {}

    /**
     * @param  list<string>  $keys  The base64 part of each key.
     * @return bool whether the guest no longer accepts them. False when it is off, has no agent,
     *              or its agent may not run commands, which is the default on RHEL and its kin.
     */
    public function remove(Server $server, array $keys): bool
    {
        if ($keys === [] || $this->osResolver->isWindows($server)) {
            return $keys === [];
        }

        $agent = $this->agent->setServer($server);

        try {
            $pid = $agent->exec(['/bin/sh', '-c', self::SCRIPT], implode("\n", $keys)."\n");

            for ($poll = 0; $poll < self::STATUS_POLLS; $poll++) {
                $status = $agent->getExecStatus($pid);

                if ($status->exited) {
                    return $status->exitCode === 0;
                }

                Sleep::for(300)->milliseconds();
            }
        } catch (GuestAgentUnavailableException) {
            return false;
        } catch (RequestException|ConnectionException $e) {
            Log::info('Could not remove SSH keys through the guest agent.', [
                'server_id' => $server->id,
                'message' => $e->getMessage(),
            ]);
        }

        return false;
    }
}

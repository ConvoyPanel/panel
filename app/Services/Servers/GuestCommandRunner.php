<?php

namespace App\Services\Servers;

use App\Data\Server\Proxmox\GuestAgent\GuestAgentExecStatusData;
use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Runs a short command in a running guest through its QEMU guest agent, and waits for it.
 */
class GuestCommandRunner
{
    private const STATUS_POLLS = 10;

    public function __construct(private ProxmoxGuestAgentClient $agent) {}

    /**
     * @param  list<string>  $command
     * @return ?GuestAgentExecStatusData Null when it didn't finish: the guest is off, has no agent,
     *                                   or its agent may not run commands, which is the default on
     *                                   RHEL and its kin.
     */
    public function run(Server $server, array $command, ?string $input = null): ?GuestAgentExecStatusData
    {
        $agent = $this->agent->setServer($server);

        try {
            $pid = $agent->exec($command, $input);

            for ($poll = 0; $poll < self::STATUS_POLLS; $poll++) {
                $status = $agent->getExecStatus($pid);

                if ($status->exited) {
                    return $status;
                }

                Sleep::for(300)->milliseconds();
            }
        } catch (GuestAgentUnavailableException) {
            return null;
        } catch (RequestException|ConnectionException $e) {
            Log::info('Could not run a command through the guest agent.', [
                'server_id' => $server->id,
                'message' => $e->getMessage(),
            ]);
        }

        return null;
    }
}

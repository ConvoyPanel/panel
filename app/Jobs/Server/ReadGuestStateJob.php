<?php

namespace App\Jobs\Server;

use App\Enums\Activity\TaskStatus;
use App\Enums\Server\PowerState;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Reads whether a guest runs after the panel started, stopped or moved it, for the lists and the
 * API: they show what was last seen, and the node is only polled once a minute.
 */
class ReadGuestStateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Until about when the next poll says it anyway. */
    public int $tries = 6;

    public int $timeout = 60;

    /** What most starts and stops take. */
    public const DELAY_SECONDS = 3;

    /** @param  ?string  $upid  the task that starts or stops the guest, which is waited for */
    public function __construct(public int $serverId, public ?string $upid = null) {}

    /** In a moment, once Proxmox has accepted a command or a move is done. */
    public static function afterCommand(Server $server, ?string $upid): void
    {
        self::dispatch($server->id, $upid)->delay(self::DELAY_SECONDS);
    }

    public function handle(ProxmoxServerClient $client, ProxmoxActivityClient $activity): void
    {
        $server = Server::query()->find($this->serverId);

        if ($server === null) {
            return;
        }

        try {
            $task = $this->upid === null ? null : $activity->setNode($server->node)->getStatus($this->upid);

            if ($task?->status === TaskStatus::RUNNING && $this->attempts() < $this->tries) {
                $this->lookAgain();

                return;
            }

            // Reading it is what records it.
            $state = $client->setServer($server)->getState();

            // Proxmox ends a start a second or two before it says that the guest runs.
            if ($task?->type === 'qmstart' && $state->powerState === PowerState::STOPPED && $this->attempts() < $this->tries) {
                $this->lookAgain();
            }
        } catch (RequestException|ConnectionException|HttpExceptionInterface) {
            // The next poll says it.
        }
    }

    /** Soon at first: most starts take a few seconds, and few take half a minute. */
    private function lookAgain(): void
    {
        $this->release($this->attempts() * self::DELAY_SECONDS);
    }
}

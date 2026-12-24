<?php

namespace App\Jobs\Server;

use App\Enums\Activity\TaskStatus;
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
    public int $tries = 5;

    public int $timeout = 60;

    /** What most starts and stops take. */
    public const DELAY_SECONDS = 3;

    private const POLL_SECONDS = 10;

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
            if ($this->upid !== null
                && $this->attempts() < $this->tries
                && $activity->setNode($server->node)->getStatus($this->upid)->status === TaskStatus::RUNNING) {
                $this->release(self::POLL_SECONDS);

                return;
            }

            // Reading it is what records it.
            $client->setServer($server)->getState();
        } catch (RequestException|ConnectionException|HttpExceptionInterface) {
            // The next poll says it.
        }
    }
}

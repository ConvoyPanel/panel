<?php

namespace App\Jobs\Server;

use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\PowerActionInProgressException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\Allocation\ISOAlreadyMountedException;
use App\Exceptions\Service\Server\Allocation\NoAvailableDiskInterfaceException;
use App\Models\ISO;
use App\Models\Server;
use App\Services\ISOs\ISOResidencyService;
use App\Services\ISOs\PendingMounts;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Servers\ServerMediaService;
use App\Support\FailureReason;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Throwable;

/** Mounts an ISO as soon as the server's node has downloaded it. */
class MountCopiedISOJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const POLL_SECONDS = 3;

    /** Between two looks at a server that is being moved, restored or rebuilt. */
    private const BUSY_SECONDS = 15;

    public bool $deleteWhenMissingModels = true;

    /** Errors in a row the node gets to answer with. */
    public int $maxExceptions = 5;

    public int $backoff = 10;

    public function __construct(
        #[WithoutRelations]
        public Server $server,
        #[WithoutRelations]
        public ISO $iso,
        public int $nodeId,
        public string $upid,
    ) {}

    public function retryUntil(): Carbon
    {
        return now()->addHours(PendingMounts::HOURS);
    }

    /**
     * @throws ConnectionException
     * @throws NoAvailableDiskInterfaceException
     * @throws RequestException
     */
    public function handle(
        ServerMediaService $media,
        ISOResidencyService $residency,
        PendingMounts $pending,
        ProxmoxTaskWatcher $tasks,
    ): void {
        // Canceled.
        if (! $pending->isWaiting($this->server, $this->iso)) {
            return;
        }

        // Moved to another node, which the ISO wasn't downloaded to.
        if ($this->server->node_id !== $this->nodeId) {
            $pending->forget($this->server, $this->iso);

            return;
        }

        $task = $tasks->finished($this->server->node, $this->upid);

        if ($task === null) {
            $this->release(self::POLL_SECONDS);

            return;
        }

        $reason = $tasks->failureReason($task);

        if ($reason === null && ! $residency->isResident($this->server->node, $this->iso)) {
            $reason = __('The download was no ISO. Its link may have expired.');
            rescue(fn () => $residency->removeBrokenCopy($this->server->node, $this->iso));
        }

        if ($reason !== null) {
            $reason = $tasks->wrongDownload(
                $this->server->node,
                $this->upid,
                $this->iso->isHosted() ? $this->iso->size : null,
            ) ?? $reason;
            $pending->fail($this->server, $this->iso, $reason);

            return;
        }

        // Whatever it is stops and starts the guest itself, and may replace its config.
        if ($this->server->lifecycle->isBusy()) {
            $this->release(self::BUSY_SECONDS);

            return;
        }

        try {
            $pending->find($this->server, $this->iso)['restarts'] ?? false
                ? $media->restartFrom($this->server, $this->iso)
                : $media->insert($this->server, $this->iso);
        } catch (ISOAlreadyMountedException) {
            // By somebody else, meanwhile.
        } catch (PowerActionInProgressException) {
            $this->release(self::POLL_SECONDS);

            return;
        } catch (RefusedException $e) {
            // Such as for a paused server, which only somebody can resume.
            $pending->fail($this->server, $this->iso, $e->getMessage(), $e->customerMessage());

            return;
        }

        $pending->forget($this->server, $this->iso);
    }

    public function failed(?Throwable $e): void
    {
        app(PendingMounts::class)->fail(
            $this->server,
            $this->iso,
            ($e === null ? null : FailureReason::ofCall($e)) ?? __('The download never finished.'),
        );
    }
}

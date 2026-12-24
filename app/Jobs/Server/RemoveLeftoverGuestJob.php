<?php

namespace App\Jobs\Server;

use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Node\NodeChangesPausedException;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Exceptions\Service\Server\LeftoverInUseException;
use App\Exceptions\Service\Server\UnrecognizedLeftoverException;
use App\Models\Node;
use App\Models\Server;
use App\Services\Nodes\UnmanagedGuestService;
use App\Services\Servers\LeftoverGuestService;
use App\Services\Servers\MigrationLeftoverService;
use App\Support\Jobs\TransientFailure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

use function now;

/**
 * Deletes the VM of a deleted server that one of its migrations left on another node, after the
 * deletion couldn't: the node was away, or the VM was half restored.
 *
 * Has all it needs in its payload, because the server and what is known of its migrations are gone
 * by now. An administrator can have imported or started the VM meanwhile, which leaves it alone
 * ({@see LeftoverGuestService}).
 *
 * Tries for a day. The node's page counts the VM among the ones that aren't in Convoy
 * ({@see UnmanagedGuestService}), so after that an administrator decides.
 */
class RemoveLeftoverGuestJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const RETRY_SECONDS = 600;

    public int $uniqueFor = 86400;

    /** For a reason that Proxmox gave, which waiting doesn't change. */
    public int $maxExceptions = 3;

    public int $backoff = self::RETRY_SECONDS;

    public function __construct(
        public int $serverId,
        public string $smbiosUuid,
        public int $nodeId,
        public int $vmid,
        /** Anchor's job that restored the VM there. */
        public ?string $installJobId = null,
    ) {}

    public function uniqueId(): string
    {
        return "{$this->nodeId}:{$this->vmid}:{$this->smbiosUuid}";
    }

    public function retryUntil(): Carbon
    {
        return now()->addDay();
    }

    public function handle(LeftoverGuestService $guests, MigrationLeftoverService $leftovers): void
    {
        $node = Node::find($this->nodeId);

        if ($node === null || $this->isServerBack()) {
            return;
        }

        try {
            $isGone = ($this->installJobId === null || $leftovers->endInstall($node, $this->installJobId))
                && $guests->remove($this->server(), $node, $this->vmid);
        } catch (LeftoverInUseException $e) {
            $this->fail($e);

            return;
        } catch (Throwable $e) {
            if (! $this->mayPass($e)) {
                throw $e;
            }

            $this->release(self::RETRY_SECONDS);

            return;
        }

        if (! $isGone) {
            $this->release(15);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error("Left the VM alone that a migration of a deleted server left on another node. The node's page counts it among the VMs that aren't in Convoy.", [
            'server' => $this->serverId,
            'node' => Node::find($this->nodeId)?->name,
            'vmid' => $this->vmid,
            'error' => $exception?->getMessage(),
        ]);
    }

    /** Whether the panel was restored from a backup that still has the server. The VM may be its only one. */
    private function isServerBack(): bool
    {
        $server = Server::find($this->serverId);

        return $server !== null
            && ! in_array($server->lifecycle, [ServerLifecycle::DELETING, ServerLifecycle::DELETION_FAILED], true);
    }

    /** What the VM is recognized by. Never saved. */
    private function server(): Server
    {
        return (new Server)->forceFill(['id' => $this->serverId, 'smbios_uuid' => $this->smbiosUuid]);
    }

    private function mayPass(Throwable $e): bool
    {
        return $e instanceof UnrecognizedLeftoverException
            || $e instanceof NodeChangesPausedException
            || $e instanceof AnchorRequestException
            || TransientFailure::is($e);
    }
}

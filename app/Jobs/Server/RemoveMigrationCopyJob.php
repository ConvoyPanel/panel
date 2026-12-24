<?php

namespace App\Jobs\Server;

use App\Enums\Server\VmidOwner;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\LeftoverInUseException;
use App\Exceptions\Service\Server\UnrecognizedLeftoverException;
use App\Models\ServerMigrationTransfer;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\LeftoverGuestService;
use App\Services\Servers\MigrationLeftoverService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

use function now;

/**
 * Deletes the copy that an undone migration left on the destination.
 *
 * Retried for a day like {@see RestartSourceGuestJob}, because the destination
 * going away is often why the migration was undone. A VMID is only a number,
 * so the VM there is deleted only when it's recognized as this server's.
 */
class RemoveMigrationCopyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $transferId) {}

    public function retryUntil(): Carbon
    {
        return now()->addDay();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60, 300];
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(
        GuestIdentityService $identity,
        LeftoverGuestService $guests,
        MigrationLeftoverService $leftovers,
    ): void {
        $transfer = ServerMigrationTransfer::find($this->transferId);
        $server = $transfer?->server;

        if ($server === null || $transfer->isPastPointOfNoReturn() || $this->isWantedNow($transfer)) {
            return;
        }

        $node = $transfer->destinationNode;
        $owner = $identity->identify($server, $node, $transfer->destination_vmid);

        if ($owner === VmidOwner::NO_GUEST) {
            // The restore may only be downloading yet, if the node couldn't be told to stop.
            if ($transfer->install_job_id === null || $leftovers->endInstall($node, $transfer->install_job_id)) {
                $transfer->update(['install_job_id' => null]);
            } else {
                $this->release(15);
            }

            return;
        }

        if ($owner === VmidOwner::ANOTHER_GUEST) {
            Log::warning('Left the VM at the VMID of an undone migration alone, because it is not the server\'s.', [
                'transfer' => $transfer->id,
                'server' => $server->id,
                'node' => $node->name,
                'vmid' => $transfer->destination_vmid,
            ]);

            return;
        }

        // Nothing in a VM that is half restored says whose it is. Anchor
        // removes the ones it didn't finish.
        if ($owner === VmidOwner::UNKNOWN) {
            throw new UnrecognizedLeftoverException($node, $transfer->destination_vmid);
        }

        // A panel restored from a backup made during the move knows nothing of how it ended. The
        // copy is then the server's only VM.
        if ($identity->identify($server) !== VmidOwner::THIS_SERVER) {
            Log::error('Left the copy of an undone migration alone, because the server has no VM on its own node.', [
                'transfer' => $transfer->id,
                'server' => $server->id,
                'node' => $node->name,
                'vmid' => $transfer->destination_vmid,
            ]);

            return;
        }

        try {
            $isGone = $guests->remove($server, $node, $transfer->destination_vmid);
        } catch (LeftoverInUseException $e) {
            // Also when it's off again later.
            $this->fail($e);

            return;
        }

        if ($isGone) {
            $transfer->update(['install_job_id' => null]);
        } else {
            $this->release(15);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $transfer = ServerMigrationTransfer::find($this->transferId);

        Log::error('Could not remove the copy that an undone migration left behind.', [
            'transfer' => $this->transferId,
            'server' => $transfer?->server_id,
            'node' => $transfer?->destinationNode->name,
            'vmid' => $transfer?->destination_vmid,
            'error' => $exception?->getMessage(),
        ]);
    }

    /** Whether the VM at that VMID belongs to a later move of the same server. */
    private function isWantedNow(ServerMigrationTransfer $transfer): bool
    {
        $server = $transfer->server;

        if ($server->node_id === $transfer->destination_node_id && $server->vmid === $transfer->destination_vmid) {
            return true;
        }

        return ServerMigrationTransfer::query()
            ->unfinished()
            ->whereKeyNot($transfer->id)
            ->where('destination_node_id', $transfer->destination_node_id)
            ->where('destination_vmid', $transfer->destination_vmid)
            ->exists();
    }
}

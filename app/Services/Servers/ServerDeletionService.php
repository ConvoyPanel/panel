<?php

namespace App\Services\Servers;

use App\Actions\Server\DeleteServerAction;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Models\Server;

class ServerDeletionService
{
    public function __construct(private DeleteServerAction $deleteServerAction) {}

    /** @param  bool  $hasGuest  What {@see Server::mayHaveGuest()} said before the deletion. */
    public function handle(Server $server, bool $noPurge = false, bool $hasGuest = true): void
    {
        // A backup still being written only matters when the backups are purged: the purge
        // would miss it. Without a purge the panel leaves every file on the node anyway, and
        // a node that was reinstalled or lost leaves a backup row that never finishes.
        $this->validateStatus($server, verifyStatusOnly: $noPurge);

        if ($noPurge) {
            $server->delete();

            return;
        }

        $deployment = $server->deployments()->create([
            'type' => DeploymentType::DELETE,
            'status' => DeploymentStatus::PENDING,
            'should_start_on_completion' => false,
            'requested_at' => now(),
        ]);

        $this->deleteServerAction->execute($deployment, $hasGuest);
    }

    public function validateStatus(Server $server, bool $verifyStatusOnly = false): void
    {
        if ($server->lifecycle !== ServerLifecycle::DELETING) {
            throw new ServerUnavailableException($server);
        }

        if (! $verifyStatusOnly) {
            if ($server->backups()->whereNull('completed_at')->exists()) {
                throw new ServerUnavailableException($server);
            }
        }
    }
}

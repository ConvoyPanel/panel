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
        $this->validateStatus($server);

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

    public function validateStatus(Server $server): void
    {
        if ($server->lifecycle !== ServerLifecycle::DELETING) {
            throw new ServerUnavailableException($server);
        }
    }
}

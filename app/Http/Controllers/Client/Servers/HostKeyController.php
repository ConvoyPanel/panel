<?php

namespace App\Http\Controllers\Client\Servers;

use App\Data\Server\ServerHostKeysData;
use App\Models\Server;
use App\Services\Servers\ServerHostKeyService;

/**
 * The guest's SSH host keys. Every sub-user gets them: they are what sshd shows anyone who
 * connects to port 22.
 */
class HostKeyController
{
    public function __construct(private ServerHostKeyService $hostKeyService) {}

    public function __invoke(Server $server): ServerHostKeysData
    {
        return $this->hostKeyService->read($server);
    }
}

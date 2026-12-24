<?php

namespace App\Services\Servers;

use App\Enums\Server\ServerFlagReason;
use App\Models\Deployment;
use App\Services\Provisioners\ProvisioningService;

/** What the panel keeps about the operating system on a server. */
class ServerImageService
{
    public function __construct(private ProvisioningService $provisioning) {}

    /**
     * The server gets the deployment's image, and what was known about the guest before it is
     * dropped. Safe to run twice.
     */
    public function replace(Deployment $deployment): void
    {
        $server = $deployment->server;

        // The guest the old scripts were written for is gone, so they will never report. Their
        // snippet comes off the node now rather than when the timeout gives up on them.
        $this->provisioning->cancelOpenRuns($server, except: $deployment);

        $server->update([
            'image_definition_id' => $deployment->image_definition_id,
            'image_version_id' => $deployment->image_version_id,
            // The new disk gets new host keys, so the old ones would only mislead.
            'host_keys' => null,
            'host_keys_fetched_at' => null,
        ]);

        // The guest whose settings weren't applied is gone.
        if ($server->flag_reason === ServerFlagReason::RESTORE_INCOMPLETE) {
            $server->clearFlag();
        }
    }
}

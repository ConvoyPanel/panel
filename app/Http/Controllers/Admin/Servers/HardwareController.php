<?php

namespace App\Http\Controllers\Admin\Servers;

use App\Data\Server\ServerHardwareData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Servers\Settings\UpdateHardwareRequest;
use App\Models\Server;
use App\Services\Servers\ServerHardwareService;

/**
 * The guest's CPU type, start on boot and guest agent. Admin only: the image chooses them at
 * build time, and the CPU type decides which nodes a guest can live-migrate between.
 */
class HardwareController
{
    public function __construct(private ServerHardwareService $hardware) {}

    public function show(Server $server): ServerHardwareData
    {
        return $this->hardware->get($server);
    }

    public function update(UpdateHardwareRequest $request, Server $server): ServerHardwareData
    {
        $changed = $this->hardware->update($server, $request->validated());

        if ($changed !== []) {
            Audit::record(
                AuditEvent::ADMIN_SERVER_HARDWARE_UPDATED,
                subject: $server,
                properties: [
                    'changed' => $changed,
                    ...array_intersect_key($request->validated(), array_flip($changed)),
                ],
            );
        }

        return $this->hardware->get($server);
    }
}

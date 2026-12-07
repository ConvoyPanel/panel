<?php

namespace App\Http\Controllers\Client\Servers;

use App\Data\Server\PortForward\PortForwardData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\PortForwardProtocol;
use App\Facades\Audit;
use App\Http\Requests\Client\Servers\PortForwards\DeletePortForwardRequest;
use App\Http\Requests\Client\Servers\PortForwards\StorePortForwardRequest;
use App\Http\Requests\Client\Servers\PortForwards\UpdatePortForwardRequest;
use App\Models\PortForward;
use App\Models\Server;
use App\Services\Servers\PortForwardService;
use Illuminate\Http\Response;

class PortForwardController
{
    public function __construct(private PortForwardService $service) {}

    public function index(Server $server)
    {
        return $this->service->settings($server);
    }

    public function store(StorePortForwardRequest $request, Server $server)
    {
        $forward = $this->service->create(
            $server,
            $request->enum('protocol', PortForwardProtocol::class),
            $request->filled('public_port') ? $request->integer('public_port') : null,
            $request->integer('private_port'),
            $request->input('description'),
        );

        $this->audit(AuditEvent::SERVER_PORT_FORWARD_CREATED, $server, $forward);

        return PortForwardData::fromModel($forward);
    }

    public function update(UpdatePortForwardRequest $request, Server $server, PortForward $portForward)
    {
        $forward = $this->service->update(
            $portForward,
            $request->enum('protocol', PortForwardProtocol::class),
            $request->integer('public_port'),
            $request->integer('private_port'),
            $request->input('description'),
        );

        $this->audit(AuditEvent::SERVER_PORT_FORWARD_UPDATED, $server, $forward);

        return PortForwardData::fromModel($forward);
    }

    public function destroy(DeletePortForwardRequest $request, Server $server, PortForward $portForward): Response
    {
        $this->service->delete($portForward);

        $this->audit(AuditEvent::SERVER_PORT_FORWARD_DELETED, $server, $portForward);

        return response()->noContent();
    }

    private function audit(AuditEvent $event, Server $server, PortForward $forward): void
    {
        Audit::record(
            $event,
            subject: $server,
            properties: [
                'protocol' => $forward->protocol->value,
                'public_port' => $forward->public_port,
                'private_port' => $forward->private_port,
            ],
        );
    }
}

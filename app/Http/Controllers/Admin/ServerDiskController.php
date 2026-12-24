<?php

namespace App\Http\Controllers\Admin;

use App\Data\Server\ServerDiskData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Servers\Disks\AddServerDiskRequest;
use App\Http\Requests\Admin\Servers\Disks\MoveServerDiskRequest;
use App\Http\Requests\Admin\Servers\Disks\ResizeServerDiskRequest;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Services\Servers\AllocationService;
use App\Services\Servers\DiskMoveService;
use Dedoc\Scramble\Attributes\Response as DocumentedResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Spatie\LaravelData\DataCollection;

class ServerDiskController
{
    public function __construct(
        private AllocationService $allocationService,
    ) {}

    /**
     * List a server's disks (primary + secondaries).
     */
    public function index(Server $server)
    {
        $this->allocationService->recordPrimaryInterface($server);

        return ServerDiskData::collect($this->disks($server), DataCollection::class);
    }

    /**
     * Add a secondary data disk. Sizes are in bytes (validated against the
     * target storage's free-for-Convoy space by the request).
     */
    public function store(AddServerDiskRequest $request, Server $server)
    {
        $disk = $this->allocationService->addDisk(
            $server,
            (int) $request->input('storage_id'),
            (int) $request->input('size'),
        );

        Audit::record(
            AuditEvent::ADMIN_SERVER_DISK_CREATED,
            subject: $server,
            properties: ['size' => $disk->size, 'storage_id' => $disk->storage_id],
        );

        return ServerDiskData::from($disk->load('storage'));
    }

    /**
     * Grow a secondary disk (shrink is rejected by the service).
     */
    public function update(ResizeServerDiskRequest $request, Server $server, ServerDisk $disk)
    {
        $previousSize = $disk->size;

        $this->allocationService->resizeDisk($server, $disk, (int) $request->input('size'));

        Audit::record(
            AuditEvent::ADMIN_SERVER_DISK_UPDATED,
            subject: $server,
            properties: ['from' => $previousSize, 'to' => (int) $request->input('size')],
        );

        return ServerDiskData::from($disk->refresh()->load('storage'));
    }

    /**
     * Remove a secondary disk and reclaim its space on Proxmox.
     */
    /**
     * Moves the disk to another storage on the node. Proxmox copies it in the background, so the
     * response says where it's going and the disk changes storage once the copy is done.
     */
    #[DocumentedResponse(200, type: 'array{data: ServerDiskData}')]
    #[DocumentedResponse(202, type: 'array{data: ServerDiskData}')]
    public function move(MoveServerDiskRequest $request, Server $server, ServerDisk $disk, DiskMoveService $moves)
    {
        $from = $disk->storage->name;
        $storage = Storage::findOrFail($request->integer('storage_id'));

        $moves->start($server, $disk, $storage);

        Audit::record(
            AuditEvent::ADMIN_SERVER_DISK_MOVED,
            subject: $server,
            properties: ['disk' => $disk->interface, 'from' => $from, 'to' => $storage->name],
        );

        return ServerDiskData::from($disk->refresh()->load(['storage', 'movingToStorage']))
            ->toResponse($request)
            ->setStatusCode($disk->isMoving() ? 202 : 200);
    }

    public function destroy(Server $server, ServerDisk $disk): Response
    {
        $properties = ['size' => $disk->size, 'disk_index' => $disk->disk_index];

        $this->allocationService->removeDisk($server, $disk);

        Audit::record(
            AuditEvent::ADMIN_SERVER_DISK_DELETED,
            subject: $server,
            properties: $properties,
        );

        return response()->noContent();
    }

    /**
     * @return Collection<int, ServerDisk>
     */
    private function disks(Server $server): Collection
    {
        return $server->disks()->with(['storage', 'movingToStorage'])->orderBy('disk_index')->get();
    }
}

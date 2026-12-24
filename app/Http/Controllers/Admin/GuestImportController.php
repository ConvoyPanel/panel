<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Server\ImportGuestAction;
use App\Data\Server\Import\GuestImportPreviewData;
use App\Data\Server\Import\ImportableGuestListData;
use App\Data\Server\ServerData;
use App\Enums\Audit\AuditEvent;
use App\Exceptions\Service\Server\GuestImportRefusedException;
use App\Exceptions\Service\Server\GuestImportStaleException;
use App\Facades\Audit;
use App\Http\Requests\Admin\Servers\ImportGuestRequest;
use App\Jobs\Server\FinishGuestImportJob;
use App\Jobs\Server\SyncServerProxmoxTagsJob;
use App\Models\Node;
use App\Services\Nodes\NodeChangePause;
use App\Services\Servers\GuestImportService;
use Illuminate\Validation\ValidationException;

/**
 * The import wizard's three calls: the guests on every node, one guest's
 * preview, and the import.
 */
class GuestImportController
{
    public function __construct(
        private GuestImportService $import,
        private ImportGuestAction $action,
        private NodeChangePause $pause,
    ) {}

    public function index(): ImportableGuestListData
    {
        return $this->import->importable();
    }

    public function show(Node $node, int $vmid): GuestImportPreviewData
    {
        return $this->import->preview($node, $vmid);
    }

    /**
     * @throws GuestImportRefusedException
     * @throws GuestImportStaleException
     * @throws ValidationException
     */
    public function store(ImportGuestRequest $request, Node $node, int $vmid): ServerData
    {
        $result = $this->action->execute($node, $vmid, $request->validated());
        $server = $result['server'];

        if ($this->pause->isActive()) {
            // The VM is left alone until the pause ends. Then its tags are copied too.
            $this->pause->deferImport($server, $result['removedInterfaces']);
        } else {
            FinishGuestImportJob::dispatch($server, $result['removedInterfaces']);
            if ($server->tags !== []) {
                SyncServerProxmoxTagsJob::dispatch($server->id);
            }
        }

        Audit::record(
            AuditEvent::ADMIN_SERVER_IMPORTED,
            subject: $server,
            properties: [
                'node' => $node->name,
                'vmid' => $vmid,
                'addresses_claimed' => $server->addresses()->count(),
                'addresses_removed' => $result['removedAddresses'],
                'interfaces_removed' => $result['removedInterfaces'],
            ],
        );

        return ServerData::from($server->load('node'))->include('node');
    }
}

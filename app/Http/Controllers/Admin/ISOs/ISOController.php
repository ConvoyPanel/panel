<?php

namespace App\Http\Controllers\Admin\ISOs;

use App\Data\Node\Storage\ISOEloquentData;
use App\Data\PaginationMeta;
use App\Enums\Audit\AuditEvent;
use App\Enums\Node\NodeStatus;
use App\Enums\Node\Storage\StorageContentType;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Outbound\BadRedirectException;
use App\Exceptions\Outbound\BlockedDestinationException;
use App\Exceptions\Outbound\UnresolvedHostException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Node\ISOLibrary\InvalidISOLinkException;
use App\Facades\Audit;
use App\Http\Requests\Admin\ISOs\QueryRemoteFileRequest;
use App\Http\Requests\Admin\ISOs\StoreISORequest;
use App\Http\Requests\Admin\ISOs\UpdateISORequest;
use App\Models\ISO;
use App\Models\Node;
use App\Models\Sorts\SortsByExpression;
use App\Models\Storage;
use App\Services\ISOs\ISOService;
use App\Services\Proxmox\Node\ProxmoxStorageClient;
use App\Support\Api\QueryBuilder;
use App\Support\Outbound\RedirectFollower;
use App\Support\PerPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The ISO library, which belongs to the panel rather than to a node.
 *
 * Adding one no longer involves choosing where it goes: an operator says what
 * it is and where the bytes are, and the first node to mount it fetches it.
 */
class ISOController
{
    /** How many nodes are asked about a link before giving up on it. */
    private const NODES_TO_ASK = 3;

    public function __construct(
        private ISOService $isos,
        private ProxmoxStorageClient $client,
    ) {}

    public function index(Request $request)
    {
        $isos = QueryBuilder::for(ISO::query())
            ->allowedFilters(['name'])
            ->defaultSort('name')
            ->allowedSorts([
                'id',
                SortsByExpression::text('name', 'iso_library.name'),
                SortsByExpression::text('file_name', 'iso_library.file_name'),
                SortsByExpression::named('size', 'nullif(iso_library.size, 0)'),
            ])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaginationMeta::paginate($isos, ISOEloquentData::class);
    }

    public function store(StoreISORequest $request)
    {
        $iso = $this->isos->create($request->validated());

        Audit::record(
            AuditEvent::ADMIN_ISO_CREATED,
            subject: $iso,
            properties: [
                'name' => $iso->name,
                'file_name' => $iso->file_name,
                'hosted' => $iso->isHosted(),
            ],
        );

        return ISOEloquentData::from($iso);
    }

    public function show(ISO $iso)
    {
        return ISOEloquentData::from($iso);
    }

    public function update(UpdateISORequest $request, ISO $iso)
    {
        $values = $request->validated();

        if (array_key_exists('sha256', $values) && $values['sha256'] !== null) {
            $values['sha256'] = strtolower($values['sha256']);
        }

        $iso->update($values);

        Audit::record(
            AuditEvent::ADMIN_ISO_UPDATED,
            subject: $iso,
            properties: ['name' => $iso->name, 'changed' => $iso->getChangedAttributeNames()],
        );

        return ISOEloquentData::from($iso);
    }

    /**
     * What a URL points at, so the add form can fill in its own blanks.
     *
     * Proxmox is the one that can answer this -- it is a node-side probe -- so
     * any node capable of holding ISOs will do. The library is panel-wide, so
     * which node answered has no bearing on the record that results.
     */
    public function queryLink(QueryRemoteFileRequest $request, RedirectFollower $redirects): JsonResponse
    {
        $nodes = Node::query()
            ->whereHas('storages', function (Builder $storages): void {
                // whereHas hands the callback a Builder without carrying the relation's model
                // through, so the scope has to be told which model it is querying.
                /** @var Builder<Storage> $storages */
                $storages->stores(StorageContentType::ISO);
            })
            ->get()
            // One that is down can't answer, and neither can one without a way out.
            ->sortByDesc(fn (Node $node) => $node->status === NodeStatus::ONLINE)
            ->take(self::NODES_TO_ASK);

        if ($nodes->isEmpty()) {
            throw RefusedException::conflict('no_iso_storage', __('No node has ISO storage, so Convoy cannot inspect that link.'));
        }

        try {
            $link = $redirects->follow($request->string('url')->toString());
        } catch (BadRedirectException|BlockedDestinationException|UnresolvedHostException $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }

        $refusal = null;

        foreach ($nodes as $node) {
            try {
                // Spelled out because a Data object answers a POST with 201, and nothing was created.
                return response()->json([
                    'data' => $this->client->setNode($node)->getFileMetadata($link),
                ]);
            } catch (InvalidISOLinkException|RequestException|ConnectionException $e) {
                $refusal ??= $e;
            }
        }

        throw $refusal instanceof InvalidISOLinkException ? $refusal : new InvalidISOLinkException;
    }

    public function destroy(ISO $iso)
    {
        $name = $iso->name;

        $this->isos->delete($iso);

        Audit::record(
            AuditEvent::ADMIN_ISO_DELETED,
            subject: $iso,
            properties: ['name' => $name],
        );

        return response()->noContent();
    }
}

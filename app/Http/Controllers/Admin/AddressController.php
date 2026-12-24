<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ipam\GenerateAddressesAction;
use App\Data\Ipam\BulkAddressResultData;
use App\Data\Ipam\GeneratedAddressesData;
use App\Data\Ipam\IpamAddressData;
use App\Data\PaginationMeta;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Exceptions\Service\Address\AddressHeldForMigrationException;
use App\Exceptions\Service\Address\AddressNotAvailableException;
use App\Exceptions\Service\Address\AddressNotReservedException;
use App\Exceptions\Service\Address\AddressReservedBySystemException;
use App\Facades\Audit;
use App\Http\Requests\Admin\Addresses\AddressMapRequest;
use App\Http\Requests\Admin\Addresses\AssignAddressRequest;
use App\Http\Requests\Admin\Addresses\BulkAddressRequest;
use App\Http\Requests\Admin\Addresses\ReserveAddressesRequest;
use App\Http\Requests\Admin\Addresses\UpdateAddressRequest;
use App\Jobs\Server\SyncNetworkSettingsJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Filters\AddressSearch;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Filters\SearchTerm;
use App\Models\Server;
use App\Models\Sorts\SortsByExpression;
use App\Services\Addresses\AddressMapService;
use App\Services\Addresses\AddressReachabilityService;
use App\Services\Addresses\BlockAddressParser;
use App\Services\Addresses\BlockAddressService;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;

class AddressController
{
    /** Above this a bulk action logs its range rather than every address in it. */
    private const AUDIT_ADDRESS_LIMIT = 50;

    public function __construct(
        private GenerateAddressesAction $generateAddressesAction,
        private BlockAddressService $addresses,
        private BlockAddressParser $parser,
        private ConnectionInterface $connection,
    ) {}

    /** Addresses in every pool. `filter[ip]` takes an address, the start of one, or a network. */
    public function search(Request $request)
    {
        $addresses = QueryBuilder::for(Address::query())
            ->with(['server.node', 'addressBlock.addressBlockGroup'])
            ->defaultSort('ip')
            ->allowedSorts(['id', 'ip'])
            ->allowedFilters([
                AllowedFilter::callback('ip', function (Builder $query, $value): void {
                    $term = trim(SearchTerm::from($value));

                    AddressSearch::isFor($term)
                        ? AddressSearch::apply($query, $term)
                        : $query->whereRaw('false');
                }),
                AllowedFilter::custom('server_id', FiltersExactTyped::bigint())->nullable(),
            ])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaginationMeta::paginate($addresses, IpamAddressData::class);
    }

    public function index(Request $request, AddressBlockGroup $addressBlockGroup, AddressBlock $addressBlock)
    {
        $addresses = QueryBuilder::for($addressBlock->addresses())
            ->with('server', 'addressBlock')
            // Address order, not insertion order. A list of a subnet that opens at .255 and counts
            // down is the reverse of how anyone reads a subnet; the inet column sorts natively.
            ->defaultSort('ip')
            ->allowedSorts([
                'id',
                'ip',
                // What is taken first: assigned, reserved, the panel's own, then available.
                SortsByExpression::named(
                    'state',
                    'case when addresses.state = ? then 0 when addresses.state = ? then 3 '
                    .'when addresses.state_reason = ? then 2 else 1 end',
                    [AddressState::Assigned->value, AddressState::Available->value, AddressStateReason::System->value],
                ),
                SortsByExpression::text('server', '(select name from servers where servers.id = addresses.server_id)'),
            ])
            ->allowedFilters(
                /*
                 * The search box on this screen is typed at partially — ".88", "203.0.113." — so an
                 * exact match answers nothing an operator actually asks. `host()` renders the inet
                 * column back to its bare address string, which is what LIKE needs; inet itself has
                 * no LIKE operator.
                 */
                AllowedFilter::callback('ip', function (Builder $query, $value): void {
                    $value = SearchTerm::from($value);

                    if ($value === '') {
                        return;
                    }

                    $query->whereRaw('host(ip) LIKE ?', ['%'.$value.'%']);
                }),
                AllowedFilter::custom('server_id', FiltersExactTyped::bigint())->nullable(),
                /*
                 * The four states an operator sees, not the three the column stores: a system
                 * reservation is a reserved row the panel made and no one can release, so it
                 * filters as its own thing. Split exactly the way CountsAddressStates counts them,
                 * so a facet's count and the rows it returns can never disagree.
                 */
                AllowedFilter::callback('state', function (Builder $query, $value): void {
                    $tokens = array_filter(
                        (array) $value,
                        fn ($token) => $token !== null && $token !== '',
                    );

                    if ($tokens === []) {
                        return;
                    }

                    $query->where(function (Builder $outer) use ($tokens): void {
                        foreach ($tokens as $token) {
                            $outer->orWhere(function (Builder $inner) use ($token): void {
                                match ($token) {
                                    'assigned' => $inner->where('state', AddressState::Assigned),
                                    'available' => $inner->where('state', AddressState::Available),
                                    'system' => $inner
                                        ->where('state', AddressState::Reserved)
                                        ->where('state_reason', AddressStateReason::System),
                                    'reserved' => $inner
                                        ->where('state', AddressState::Reserved)
                                        ->where(fn (Builder $reason) => $reason
                                            ->whereNull('state_reason')
                                            ->orWhere('state_reason', '!=', AddressStateReason::System)),
                                    // An unrecognized token matches nothing. A filter that silently
                                    // widens the result set is worse than one that returns none.
                                    default => $inner->whereRaw('1 = 0'),
                                };
                            });
                        }
                    });
                }),
            )
            ->paginate(PerPage::from($request))->appends(
                $request->query(),
            );

        return PaginationMeta::paginate($addresses, IpamAddressData::class);
    }

    public function generate(AddressBlockGroup $addressBlockGroup, AddressBlock $addressBlock)
    {
        $result = $this->generateAddressesAction->execute($addressBlock);

        Audit::record(
            AuditEvent::ADMIN_ADDRESS_GENERATED,
            subject: $addressBlock,
            properties: ['base_ip' => $addressBlock->base_ip],
        );

        return GeneratedAddressesData::from($result);
    }

    public function update(UpdateAddressRequest $request, AddressBlockGroup $addressBlockGroup, AddressBlock $addressBlock, Address $address)
    {
        return $this->save($address, $request->validated());
    }

    /**
     * Give a free address to a server, named by the address itself. It needn't have a row yet, so
     * this works in a block that creates its addresses on demand.
     */
    public function assign(AssignAddressRequest $request, AddressBlockGroup $addressBlockGroup, AddressBlock $addressBlock, AddressReachabilityService $reachability)
    {
        return $this->connection->transaction(function () use ($request, $addressBlock, $reachability) {
            [$ip] = $this->parser->units($addressBlock, [$request->validated('address')], 'address');
            $address = $this->addresses->takeFree($addressBlock, $ip, 'address');
            $server = Server::findOrFail($request->validated('server_id'));

            if (! $reachability->isReachable($address, $server->node)) {
                throw ValidationException::withMessages([
                    'server_id' => __("The address's pool isn't attached to the server's node."),
                ]);
            }

            return $this->save($address, ['server_id' => $server->id]);
        });
    }

    /** @param  array<string, mixed>  $validated */
    private function save(Address $address, array $validated): IpamAddressData
    {
        $this->connection->transaction(function () use ($address, $validated) {
            $oldServerId = $address->server_id;

            // Keep state in lock-step with the manual assignment (reserved addresses can't reach
            // here — UpdateAddressRequest rejects assigning them).
            if (array_key_exists('server_id', $validated)) {
                $validated['state'] = filled($validated['server_id'])
                    ? AddressState::Assigned
                    : AddressState::Available;
                $validated['state_reason'] = null;
                // A note says why an address is held; assigned or freed, it no longer is.
                $validated['note'] = null;
            }

            $address->update($validated);

            if (array_key_exists('server_id', $validated) && $oldServerId !== $validated['server_id']) {
                if (filled($oldServerId)) {
                    $oldServer = Server::find($oldServerId);
                    if ($oldServer) {
                        dispatch(new SyncNetworkSettingsJob($oldServer));
                    }
                }

                if (filled($validated['server_id'])) {
                    $newServer = Server::find($validated['server_id']);
                    if ($newServer) {
                        dispatch(new SyncNetworkSettingsJob($newServer));
                    }
                }
            }

            Audit::record(
                AuditEvent::ADMIN_ADDRESS_UPDATED,
                subject: $address,
                properties: [
                    'address' => $address->ip,
                    'changed' => $address->getChangedAttributeNames(),
                ],
            );
        });

        $address->load('server', 'addressBlock');

        return IpamAddressData::from($address);
    }

    /**
     * Hold addresses out of the pool, whether or not they have a row yet. The ones that aren't free
     * are skipped and counted, as {@see bulk()} does, unless that leaves nothing to reserve.
     */
    public function reserve(ReserveAddressesRequest $request, AddressBlockGroup $addressBlockGroup, AddressBlock $addressBlock)
    {
        $note = filled($request->validated('note')) ? trim($request->validated('note')) : null;
        $units = $this->parser->units($addressBlock, $request->validated('addresses'), 'addresses');

        $reserved = $this->connection->transaction(function () use ($addressBlock, $units, $note): array {
            $reserved = $this->addresses->reserve($addressBlock, $units, $note);

            if ($reserved === []) {
                throw new AddressNotAvailableException;
            }

            $this->auditBatch(
                AuditEvent::ADMIN_ADDRESS_RESERVED,
                $addressBlock,
                $reserved,
                $note !== null ? ['note' => $note] : [],
            );

            return $reserved;
        });

        return new BulkAddressResultData(
            action: 'reserve',
            affected: count($reserved),
            skipped: count($units) - count($reserved),
        );
    }

    public function unreserve(AddressBlockGroup $addressBlockGroup, AddressBlock $addressBlock, Address $address)
    {
        if ($address->state !== AddressState::Reserved) {
            throw new AddressNotReservedException;
        }

        // Network / broadcast / gateway are reserved by the panel, not by an operator — freeing them
        // would let the allocator hand a structural address to a VM.
        if ($address->isSystemReserved()) {
            throw new AddressReservedBySystemException;
        }

        // A migration's destination binding belongs to a task in flight, not to
        // an operator. It releases itself when the task lands either way.
        if ($address->state_reason === AddressStateReason::Migration) {
            throw new AddressHeldForMigrationException;
        }

        $address->update(['state' => AddressState::Available, 'state_reason' => null, 'note' => null]);

        Audit::record(
            AuditEvent::ADMIN_ADDRESS_UNRESERVED,
            subject: $address,
            properties: ['address' => $address->ip],
        );

        $address->load('server', 'addressBlock');

        return IpamAddressData::from($address);
    }

    /** The block's address space as a grid, drawn whole or, for a large block, a part at a time. */
    public function map(AddressMapRequest $request, AddressBlockGroup $addressBlockGroup, AddressBlock $addressBlock, AddressMapService $map)
    {
        return $map->read($addressBlock, $request->validated('at'), $request->validated('find'))->toArray();
    }

    /**
     * Release or delete a selection of addresses in one request.
     *
     * The rules are the single-address ones, applied by skipping rather than throwing: a
     * selection made by hand out of a table will contain rows the action does not apply to, and
     * rejecting the whole batch because one of them is system-reserved makes the action unusable.
     * What was skipped comes back in the result so the UI can say so.
     */
    public function bulk(BulkAddressRequest $request, AddressBlockGroup $addressBlockGroup, AddressBlock $addressBlock)
    {
        $action = $request->validated('action');

        // Scoped to the block in the URL, so an id from another block cannot be reached by
        // guessing it into the body.
        $addresses = $addressBlock->addresses()
            ->whereIn('id', $request->validated('ids'))
            ->get();

        $eligible = $addresses->filter(fn (Address $address) => match ($action) {
            'release' => $address->state === AddressState::Reserved
                && ($address->state_reason?->isOperatorReleasable() ?? true),
            // Deleting an address out from under a running server breaks its networking. The
            // single-address route allows it deliberately (one address, one decision); doing it to
            // a whole selection is a different risk, so assigned addresses are left alone here.
            // The network, broadcast and gateway stay too: the panel holds them back itself.
            'delete' => $address->state !== AddressState::Assigned && ! $address->isSystemReserved(),
            default => false,
        });

        $this->connection->transaction(function () use ($action, $eligible, $addressBlock): void {
            $ids = $eligible->pluck('id');

            if ($ids->isEmpty()) {
                return;
            }

            match ($action) {
                'release' => $addressBlock->addresses()->whereIn('id', $ids)->update([
                    'state' => AddressState::Available,
                    'state_reason' => null,
                    'note' => null,
                ]),
                'delete' => $addressBlock->addresses()->whereIn('id', $ids)->delete(),
                default => null,
            };

            $this->auditBatch(
                $action === 'release' ? AuditEvent::ADMIN_ADDRESS_UNRESERVED : AuditEvent::ADMIN_ADDRESS_DELETED,
                $addressBlock,
                $eligible->pluck('ip')->all(),
            );
        });

        return new BulkAddressResultData(
            action: $action,
            affected: $eligible->count(),
            skipped: $addresses->count() - $eligible->count(),
        );
    }

    /**
     * One entry for the batch rather than one per address: the operator performed a single action,
     * and a log that reads as thousands of separate decisions hides that.
     *
     * The addresses themselves are listed only while the list is still worth reading. A drag across
     * a whole block would otherwise write tens of thousands of characters into a properties column
     * nobody can scan; past that, the range says the same thing.
     *
     * @param  non-empty-list<string>  $ips
     * @param  array<string, mixed>  $extra
     */
    private function auditBatch(AuditEvent $event, AddressBlock $addressBlock, array $ips, array $extra = []): void
    {
        Audit::record(
            $event,
            subject: $addressBlock,
            properties: [
                'count' => count($ips),
                ...(count($ips) <= self::AUDIT_ADDRESS_LIMIT
                    ? ['addresses' => $ips]
                    : ['first' => $ips[0], 'last' => $ips[count($ips) - 1]]),
                ...$extra,
            ],
        );
    }

    public function destroy(AddressBlockGroup $addressBlockGroup, AddressBlock $addressBlock, Address $address): Response
    {
        if ($address->isSystemReserved()) {
            throw new AddressReservedBySystemException;
        }

        $this->connection->transaction(function () use ($address) {
            $ip = $address->ip;

            $address->delete();

            Audit::record(
                AuditEvent::ADMIN_ADDRESS_DELETED,
                subject: $address,
                properties: ['address' => $ip],
            );

            if ($address->server) {
                dispatch(new SyncNetworkSettingsJob($address->server));
            }
        });

        return response()->noContent();
    }
}

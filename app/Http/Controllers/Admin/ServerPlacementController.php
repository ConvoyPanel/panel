<?php

namespace App\Http\Controllers\Admin;

use App\Data\Server\Placement\ServerPlacementData;
use App\Http\Requests\Admin\Servers\ShowServerPlacementRequest;
use App\Services\Servers\ServerPlacementResolver;

/** Where a server that isn't created yet would go, by the rules that place it when it is. */
class ServerPlacementController
{
    public function show(ShowServerPlacementRequest $request, ServerPlacementResolver $resolver): ServerPlacementData
    {
        $number = fn (string $key): ?int => $request->validated($key) === null ? null : (int) $request->validated($key);
        $nodeId = $number('node_id');

        return $resolver->resolve(
            tags: $nodeId === null ? array_values($request->validated('node_tags') ?? []) : null,
            nodeId: $nodeId,
            storageId: $number('storage_id'),
            networkInterfaceId: $number('network_interface_id'),
            cpu: $number('cpu') ?? 0,
            memory: $number('memory') ?? 0,
            disk: $number('disk') ?? 0,
            ipv4Count: $number('addresses_ipv4_count') ?? 0,
            ipv6Count: $number('addresses_ipv6_count') ?? 0,
            vlanTag: $number('vlan_tag'),
            keepsToBridge: $number('network_interface_id') !== null && $request->exists('vlan_tag'),
        );
    }
}

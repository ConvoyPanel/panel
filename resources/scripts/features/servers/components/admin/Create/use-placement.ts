import {
    type PlacementQuestion,
    type ServerNetwork,
    placementQuery,
} from '@/features/servers/placement/api.ts'
import { useQuery } from '@tanstack/react-query'
import { type Control, useWatch } from 'react-hook-form'

import type { ServerFormInput } from './form'

const MIB = 1024 * 1024

const bytes = (gib: unknown) =>
    Math.max(0, Math.round((Number(gib) || 0) * 1024) * MIB) || undefined

const count = (value: unknown) =>
    Math.min(100, Math.max(0, Math.trunc(Number(value) || 0)))

/** Whether a network is the one the form holds. */
const isChosenNetwork = (
    network: Pick<ServerNetwork, 'networkInterfaceId' | 'vlanTag'>,
    networkInterfaceId: unknown,
    vlanTag: unknown
) =>
    String(network.networkInterfaceId) === String(networkInterfaceId) &&
    String(network.vlanTag ?? '') === String(vlanTag ?? '')

/**
 * Where the panel would put the server in the form, asked as its size, preset
 * and node change. The storage and network stay the panel's pick until one is
 * chosen, so creating it follows the same answer.
 */
const usePlacement = (control?: Control<ServerFormInput, any, any>) => {
    const [
        nodeId,
        nodeAuto,
        nodeTags,
        storageId,
        cpu,
        memory,
        disk,
        ipv4,
        ipv6,
        addressMode,
        networkInterfaceId,
        vlanTag,
    ] = useWatch({
        control: control as Control<any>,
        name: [
            'nodeId',
            'nodeAuto',
            'nodeTags',
            'storageId',
            'cpu',
            'memory',
            'disk',
            'addressesIpv4Count',
            'addressesIpv6Count',
            'addressMode',
            'networkInterfaceId',
            'vlanTag',
        ],
    })

    const isAuto = nodeAuto !== false
    const question: PlacementQuestion = {
        nodeId: isAuto ? null : Number(nodeId) || null,
        nodeTags: nodeTags ?? [],
        storageId: Number(storageId) || null,
        // Ids on the node they were chosen on, which an automatic pick can
        // leave.
        network:
            networkInterfaceId && !isAuto
                ? {
                      networkInterfaceId: Number(networkInterfaceId),
                      vlanTag: vlanTag ? Number(vlanTag) : null,
                  }
                : null,
        cpu: Math.max(1, Math.trunc(Number(cpu) || 1)),
        memory: bytes(memory),
        disk: bytes(disk),
        // Addresses picked by hand aren't counted against a network.
        ipv4Count: addressMode === 'manual' ? 0 : count(ipv4),
        ipv6Count: addressMode === 'manual' ? 0 : count(ipv6),
    }

    const query = useQuery({
        ...placementQuery(question),
        enabled: isAuto || question.nodeId !== null,
    })

    const networks = query.data?.networks ?? []
    const network =
        networks.find(item =>
            isChosenNetwork(item, networkInterfaceId, vlanTag)
        ) ??
        query.data?.network ??
        null

    return {
        ...query,
        question,
        /** The one chosen by hand, or else the panel's pick. */
        network,
        /** Several networks would do, and none is chosen. */
        asksForNetwork:
            query.data?.problem === 'network_not_chosen' && network === null,
    }
}

export default usePlacement

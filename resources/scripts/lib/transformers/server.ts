import { Server, ServerStateData, ServerTimepointData } from '@/types/server.ts'

import { rawDataToNode } from '@/lib/transformers/node'

export const rawDataToServer = (data: any): Server => ({
    id: data.id,
    isOwner: data.isOwner ?? false,
    permissions: data.permissions ?? [],
    uuid: data.uuid,
    uuidShort: data.uuidShort,
    externalId: data.externalId ?? null,
    tags: data.tags ?? [],
    nodeId: data.nodeId,
    networkInterfaceId: data.networkInterfaceId,
    node: data.node ? rawDataToNode(data.node.data ?? data.node) : undefined,
    userId: data.userId,
    owner: data.owner ?? undefined,
    image: data.image,
    match: data.match ?? null,
    vmid: data.vmid,
    hostname: data.hostname,
    address: data.address ?? null,
    addresses: data.addresses ?? [],
    name: data.name,
    description: data.description,
    lifecycle: data.lifecycle,
    suspendedAt: data.suspendedAt ?? null,
    suspensionReason: data.suspensionReason ?? null,
    suspendedBy: data.suspendedBy,
    flaggedAt: data.flaggedAt ?? null,
    flagReason: data.flagReason ?? null,
    flagProperties: data.flagProperties ?? null,
    isNodeUnreachable: data.isNodeUnreachable ?? false,
    isGuestMissing: data.isGuestMissing ?? false,
    waitsToMoveTo: data.waitsToMoveTo ?? null,
    powerState: data.powerState ?? null,
    cpu: data.cpu,
    memory: data.memory,
    disk: data.disk,
    diskSizes: data.diskSizes ?? [],
    backup: {
        countLimit: data.backupCountLimit,
        sizeLimit: data.backupSizeLimit,
        hasStorage: data.hasBackupStorage,
    },
    bandwidth: {
        usage: data.bandwidthUsage,
        limit: data.bandwidthLimit,
        resetDay: data.bandwidthResetDay ?? new Date(data.createdAt).getDate(),
        speedLimit: data.speedLimit,
        resetsAt: data.bandwidthResetsAt,
        overagePenalty: data.overagePenalty,
        effectivePenalty: data.effectiveOveragePenalty,
    },
    pendingChanges: data.pendingChanges ?? [],
    vlanTag: data.vlanTag,
    // laravel-data wraps a list inside another object in a `data` key.
    addressChange: data.addressChange && {
        ...data.addressChange,
        addresses:
            data.addressChange.addresses.data ?? data.addressChange.addresses,
        ports: data.addressChange.ports.data ?? data.addressChange.ports,
    },
    createdAt: new Date(data.createdAt),
})

export const rawDataToServerStateData = (data: any): ServerStateData => ({
    powerState: data.powerState,
    cpuUsed: data.cpuUsed,
    memoryTotal: data.memoryTotal,
    memoryUsed: data.memoryUsed,
    uptime: data.uptime,
    pendingPowerAction: data.pendingPowerAction ?? null,
    lastPowerAction: data.lastPowerAction ?? null,
    diskRead: data.diskRead ?? null,
    diskWrite: data.diskWrite ?? null,
    netIn: data.netIn ?? null,
    netOut: data.netOut ?? null,
})

export const rawDataToServerTimepointData = (
    data: any
): ServerTimepointData => ({
    cpuUsed: data.cpuUsed,
    memoryUsed: data.memoryUsed,
    network: {
        in: data.network.in,
        out: data.network.out,
    },
    disk: {
        write: data.disk.write,
        read: data.disk.read,
    },
    timestamp: new Date(data.timestamp),
})

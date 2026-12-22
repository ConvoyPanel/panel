import { type FlagProperties, joinNames } from '@/features/servers/flag-copy.ts'
import { t } from '@lingui/core/macro'

/**
 * The wording for every cluster flag. The backend stores the reason key and a
 * properties bag, never the sentence; see `features/servers/flag-copy.ts`.
 */

type ClusterFlagReason = App.Enums.Cluster.ClusterFlagReason

const names = (properties: FlagProperties, key: string): string => {
    const value = properties?.[key]

    return joinNames(
        Array.isArray(value)
            ? value.filter((item): item is string => typeof item === 'string')
            : []
    )
}

const CLUSTER_FLAG_COPY: Record<
    ClusterFlagReason,
    (properties: FlagProperties) => string
> = {
    disjoint_members: p => {
        const reported = names(p, 'reported')
        const recorded = names(p, 'recorded')

        return t`Proxmox reports ${reported} in this cluster, but Convoy has ${recorded} on record. Storage sync, server placement sync and migrations inside the cluster are paused. If Proxmox is right, confirm its members. Convoy's other nodes here are then kept as a separate cluster.`
    },
}

export const describeClusterFlag = (
    reason: ClusterFlagReason,
    properties: FlagProperties
): string => CLUSTER_FLAG_COPY[reason](properties)

import { useImageGroups } from '@/features/images/api.ts'
import { useImageDefinitions } from '@/features/images/definitions/api.ts'
import { useNetworkInterfaces } from '@/features/nodes/network-interfaces/api.ts'
import { useStorages } from '@/features/nodes/storages/api.ts'
import { useServerPresets } from '@/features/servers/presets/api.ts'
import { useUser } from '@/features/users/api.ts'
import type { Address } from '@/types/address.ts'
import { listSeparator } from '@/utils/list.ts'
import { useLingui } from '@lingui/react/macro'
import { useWatch } from 'react-hook-form'

import { type StepId, formatGib } from '../form'
import { useNodeOptions } from '../pickers/NodePicker'

/** The form's answers, resolved to the names the review and step list show. */
export const useChosen = () => {
    const values = useWatch()
    const nodeId = values.nodeId ? Number(values.nodeId) : null

    const { data: owner } = useUser(
        values.userId ? Number(values.userId) : null
    )
    const { data: nodes } = useNodeOptions()
    const { data: storages } = useStorages(nodeId ?? undefined)
    const { data: interfaces } = useNetworkInterfaces(nodeId)
    const { data: presets } = useServerPresets()
    const { data: groups } = useImageGroups({})
    const { data: images } = useImageDefinitions(
        values.imageGroupId || null,
        {}
    )

    const storageOf = (id: unknown) =>
        storages?.find(storage => String(storage.id) === String(id))

    return {
        values,
        owner,
        node: nodes?.items.find(node => node.id === nodeId),
        storage: storageOf(values.storageId),
        storageOf,
        networkInterface: interfaces?.find(
            item => String(item.id) === values.networkInterfaceId
        ),
        preset: presets?.find(preset => preset.uuid === values.presetUuid),
        image: images?.find(image => image.uuid === values.imageUuid),
        imageGroup: groups?.find(group => group.uuid === values.imageGroupId),
    }
}

/** Addresses given at creation: `1 IPv4`, `1 IPv4, 1 IPv6`, or none. */
export const describeAddressCounts = (ipv4: unknown, ipv6: unknown) =>
    [
        Number(ipv4) > 0 && `${Number(ipv4)} IPv4`,
        Number(ipv6) > 0 && `${Number(ipv6)} IPv6`,
    ]
        .filter(Boolean)
        .join(listSeparator())

/** The counts, or the addresses themselves when they were picked by hand. */
export const describeAddressChoice = (values: Record<string, any>) =>
    values.addressMode === 'manual'
        ? ((values.addresses ?? []) as Address[])
              .map(address => address.ip)
              .join(listSeparator())
        : describeAddressCounts(
              values.addressesIpv4Count,
              values.addressesIpv6Count
          )

/** The chosen value each step shows under its label in the step list. */
export const useStepSummary = (): Record<StepId, string | null> => {
    const { t } = useLingui()
    const { values, owner, node, preset, networkInterface, image } = useChosen()

    const join = (...parts: (string | null | undefined | false)[]) =>
        parts.filter(Boolean).join(' · ') || null

    return {
        owner: join(owner?.name, node?.displayName),
        size:
            preset?.name ??
            (Number(values.cpu) > 0
                ? `${Number(values.cpu)} vCPU · ${formatGib(values.memory)}`
                : null),
        network: join(networkInterface?.name, describeAddressChoice(values)),
        os: values.deferredOsSelection
            ? t`Owner chooses`
            : (image?.name ?? null),
        review: null,
    }
}

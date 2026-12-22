import HardwareController from '@/wayfinder/actions/App/Http/Controllers/Admin/Servers/HardwareController'
import { msg } from '@lingui/core/macro'
import { queryOptions, useQuery } from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'

export type ServerHardware = App.Data.Server.ServerHardwareData

// Served under both the panel and Application prefixes; reference the admin route.
const showRoute =
    HardwareController.show['/api/admin/servers/{server}/settings/hardware']
const updateRoute =
    HardwareController.update['/api/admin/servers/{server}/settings/hardware']

/**
 * CPU models offered by name. Any model QEMU knows can be typed in; these are
 * the ones a choice is usually between.
 */
export const CPU_TYPES = [
    {
        value: 'host',
        label: 'host',
        hint: msg`The node’s own CPU. Fastest; live migration only between identical CPUs.`,
    },
    {
        value: 'x86-64-v2-AES',
        label: 'x86-64-v2-AES',
        hint: msg`Runs on any recent x86 node, so live migration works between them.`,
    },
    {
        value: 'x86-64-v3',
        label: 'x86-64-v3',
        hint: msg`Needs AVX2 on every node.`,
    },
    {
        value: 'x86-64-v4',
        label: 'x86-64-v4',
        hint: msg`Needs AVX-512 on every node.`,
    },
    { value: 'kvm64', label: 'kvm64', hint: msg`Oldest and most compatible.` },
    {
        value: 'max',
        label: 'max',
        hint: msg`Every feature QEMU can give the guest on this node.`,
    },
] as const

export const serverHardwareQuery = (serverUuid: string) =>
    queryOptions({
        queryKey: ['admin', 'servers', serverUuid, 'hardware'] as const,
        queryFn: async () =>
            (
                await apiFetch<DataResponse<ServerHardware>>(
                    showRoute(serverUuid)
                )
            ).data,
        // Read from the node each time; an unreachable one is a settled answer.
        retry: false,
    })

export const useServerHardware = (serverUuid: string, enabled = true) =>
    useQuery({ ...serverHardwareQuery(serverUuid), enabled })

export const updateServerHardware = async (
    serverUuid: string,
    payload: Partial<{
        cpuType: string
        startOnBoot: boolean
        qemuAgent: boolean
    }>
): Promise<ServerHardware> =>
    (
        await apiFetch<DataResponse<ServerHardware>>(updateRoute(serverUuid), {
            body: {
                cpu_type: payload.cpuType,
                start_on_boot: payload.startOnBoot,
                qemu_agent: payload.qemuAgent,
            },
        })
    ).data

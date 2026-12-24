import { HardwareSchema } from '@/types/image.ts'
import ImageSchemaController from '@/wayfinder/actions/App/Http/Controllers/Admin/Images/ImageSchemaController'
import { queryOptions, useQuery } from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'

const schemaRoute = ImageSchemaController['/api/admin/images/schema']

/**
 * Proxmox's own parameter definitions, so the hardware form builds itself.
 *
 * Fetched per node when one is in scope: PVE's enums and defaults move between
 * releases, and the only version whose opinion matters is the one the create
 * call will land on.
 */
export const getHardwareSchema = async (
    nodeId?: number | null
): Promise<HardwareSchema> => {
    const { data: raw } = await apiFetch<DataResponse<any>>(schemaRoute(), {
        params: nodeId ? { node_id: nodeId } : undefined,
        // Its keys are Proxmox's.
        keepNames: true,
    })

    return {
        nodeId: raw.node_id ?? null,
        parameters: raw.parameters ?? {},
        metaKeys: raw.meta_keys ?? [],
        defaults: raw.defaults ?? {},
    }
}

export const hardwareSchemaQueries = {
    all: () => ['admin', 'images', 'schema'] as const,
    forNode: (nodeId?: number | null) =>
        queryOptions({
            queryKey: [...hardwareSchemaQueries.all(), nodeId ?? null] as const,
            queryFn: () => getHardwareSchema(nodeId),
            // It only changes when a node is upgraded.
            staleTime: 1000 * 60 * 60,
        }),
}

export const useHardwareSchema = (nodeId?: number | null) =>
    useQuery(hardwareSchemaQueries.forNode(nodeId))

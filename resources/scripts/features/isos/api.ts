import ISOController from '@/wayfinder/actions/App/Http/Controllers/Admin/ISOs/ISOController'
import ISOUploadController from '@/wayfinder/actions/App/Http/Controllers/Admin/ISOs/ISOUploadController'
import { t } from '@lingui/core/macro'
import { keepPreviousData, queryOptions, useQuery } from '@tanstack/react-query'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'
import axios from '@/lib/axios'

export interface ISO {
    uuid: string
    name: string
    /** What this ISO is called on every node that fetches it. */
    fileName: string
    /** Set when the operator hosts it; null when the panel does. */
    url: string | null
    isHosted: boolean
    sha256: string | null
    size: number | null
    isAdminOnly: boolean
    createdAt: string
}

/**
 * A source, and only one of them: a link the operator hosts, or a file uploaded
 * to the panel. Both answer the same question, so allowing both would leave a
 * question about which one a node was handed.
 */
export const isoSchema = z
    .object({
        name: z.string().min(1).max(40),
        fileName: z
            .string()
            .min(1)
            .max(191)
            .endsWith('.iso', {
                error: () => t`The file name must end in .iso`,
            }),
        url: z.string().url().nullable(),
        path: z.string().nullable(),
        sha256: z
            .string()
            .regex(/^[a-f0-9]{64}$/i)
            .nullable(),
        size: z.coerce.number().min(0).nullable(),
        isAdminOnly: z.boolean(),
    })
    .refine(iso => !!iso.url !== !!iso.path, {
        error: () => t`Give the ISO a URL or upload a file, not both.`,
        path: ['url'],
    })

const indexRoute = ISOController.index['/api/admin/isos']
const storeRoute = ISOController.store['/api/admin/isos']
const updateRoute = ISOController.update['/api/admin/isos/{iso}']
const destroyRoute = ISOController.destroy['/api/admin/isos/{iso}']
const queryLinkRoute =
    ISOController.queryLink['/api/admin/isos/query-remote-file']
const uploadRoute = ISOUploadController.store['/api/admin/isos/uploads']

interface Paginated {
    items: ISO[]
    pagination: App.Data.PaginationMeta
}

export const getISOs = async (
    search?: string,
    sort?: string
): Promise<Paginated> =>
    apiFetch<Paginated>(indexRoute(), {
        params: { 'filter[name]': search || undefined, sort },
    })

export const isoQueries = {
    all: () => ['admin', 'isos'] as const,
    list: (search?: string, sort?: string) =>
        queryOptions({
            queryKey: [...isoQueries.all(), search ?? '', sort ?? ''] as const,
            queryFn: () => getISOs(search, sort),
            placeholderData: keepPreviousData,
        }),
}

export const useISOs = (search?: string, sort?: string) =>
    useQuery(isoQueries.list(search, sort))

const toBody = ({
    fileName,
    isAdminOnly,
    ...rest
}: z.infer<typeof isoSchema>) => ({
    ...rest,
    file_name: fileName,
    is_admin_only: isAdminOnly,
})

export const createISO = async (
    values: z.infer<typeof isoSchema>
): Promise<ISO> =>
    (await apiFetch<DataResponse<ISO>>(storeRoute(), { body: toBody(values) }))
        .data

/**
 * The label and visibility, and optionally the file name, URL (a linked ISO
 * only) and checksum. A new checksum needs a new file name.
 */
export const updateISO = async (
    uuid: string,
    values: {
        name: string
        isAdminOnly: boolean
        fileName?: string
        url?: string
        sha256?: string | null
    }
): Promise<ISO> =>
    (
        await apiFetch<DataResponse<ISO>>(updateRoute(uuid), {
            body: {
                name: values.name,
                is_admin_only: values.isAdminOnly,
                ...(values.fileName === undefined
                    ? {}
                    : { file_name: values.fileName }),
                ...(values.url === undefined ? {} : { url: values.url }),
                ...(values.sha256 === undefined
                    ? {}
                    : { sha256: values.sha256 }),
            },
        })
    ).data

export const deleteISO = async (uuid: string): Promise<void> => {
    await apiFetch(destroyRoute(uuid))
}

/** Asks Proxmox what a URL points at, so the form can fill its own blanks. */
export const queryRemoteFile = async (
    link: string
): Promise<{ fileName: string; size: number | null }> => {
    const data = await apiFetch<any>(queryLinkRoute(), { body: { link } })

    return {
        fileName: data.data?.fileName ?? data.fileName,
        size: data.data?.size ?? data.size,
    }
}

export interface UploadedISO {
    path: string
    sha256: string
    size: number
    fileName: string
}

export const uploadISO = async (
    file: File,
    onProgress?: (fraction: number) => void
): Promise<UploadedISO> => {
    const body = new FormData()
    body.append('file', file)

    const { data } = await axios.request<any>({
        url: uploadRoute().url,
        method: uploadRoute().method,
        data: body,
        headers: { 'Content-Type': 'multipart/form-data' },
        onUploadProgress: event => {
            if (onProgress && event.total) {
                onProgress(event.loaded / event.total)
            }
        },
    })

    return {
        path: data.path,
        sha256: data.sha256,
        size: data.size,
        fileName: data.file_name,
    }
}

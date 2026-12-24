import ISOUploadController from '@/wayfinder/actions/App/Http/Controllers/Admin/ISOs/ISOUploadController'
import ImageUploadController from '@/wayfinder/actions/App/Http/Controllers/Admin/Images/ImageUploadController'

import { type DataResponse, apiFetch } from '@/lib/api'

/**
 * A disk image or an ISO is handed over in pieces.
 *
 * One request was the wrong shape for a ten-gigabyte file: Cloudflare rejects a
 * body over 100 MB on most plans, and a connection that drops at 90% of a
 * single POST costs the whole transfer. So an upload is opened, appended to,
 * and finished — and the offset the server reports is what makes a dropped
 * connection cost one chunk instead of everything.
 */

/** What is being uploaded. The protocol is the same, the permission isn't. */
export type UploadKind = 'image' | 'iso'

const images = '/api/admin/images/uploads'
const isos = '/api/admin/isos/uploads'

const routes = {
    image: {
        open: ImageUploadController.store[images],
        state: ImageUploadController.show[`${images}/{image_upload}`],
        append: ImageUploadController.append[`${images}/{image_upload}`],
        finalize:
            ImageUploadController.finalize[`${images}/{image_upload}/finalize`],
        cancel: ImageUploadController.destroy[`${images}/{image_upload}`],
    },
    iso: {
        open: ISOUploadController.store[isos],
        state: ISOUploadController.show[`${isos}/{image_upload}`],
        append: ISOUploadController.append[`${isos}/{image_upload}`],
        finalize:
            ISOUploadController.finalize[`${isos}/{image_upload}/finalize`],
        cancel: ISOUploadController.destroy[`${isos}/{image_upload}`],
    },
}

/** Where an upload has got to, and how much travels in one request. */
export interface UploadState {
    uuid: string
    offset: number
    size: number
    chunkSize: number
    fileName: string
    format: string
}

/** What a form needs, once the file is assembled and hashed. */
export interface UploadedFile {
    path: string
    sha256: string
    size: number
    fileName: string
}

export interface UploadedDisk extends UploadedFile {
    virtualSize: number
    format: string
}

const toState = ({ data: raw }: DataResponse<any>): UploadState => ({
    uuid: raw.uuid,
    offset: raw.offset,
    size: raw.size,
    chunkSize: raw.chunk_size,
    fileName: raw.file_name,
    format: raw.format,
})

export const openUpload = async (
    kind: UploadKind,
    file: File
): Promise<UploadState> =>
    toState(
        await apiFetch<DataResponse<any>>(routes[kind].open(), {
            body: { file_name: file.name, size: file.size },
        })
    )

export const getUpload = async (
    kind: UploadKind,
    uuid: string
): Promise<UploadState> =>
    toState(await apiFetch<DataResponse<any>>(routes[kind].state(uuid)))

/**
 * Send one chunk at `offset`.
 *
 * The body is the bytes themselves rather than a form field: a multipart POST
 * would put the chunk back through PHP's upload handling and reimpose the very
 * limits this exists to get out from under.
 */
export const appendChunk = async (
    kind: UploadKind,
    uuid: string,
    chunk: Blob,
    offset: number,
    options: {
        signal?: AbortSignal
        onProgress?: (sentInChunk: number) => void
    } = {}
): Promise<UploadState> =>
    toState(
        await apiFetch<DataResponse<any>>(routes[kind].append(uuid), {
            body: chunk,
            headers: {
                'Upload-Offset': String(offset),
                'Content-Type': 'application/offset+octet-stream',
            },
            signal: options.signal,
            onUploadProgress: loaded => options.onProgress?.(loaded),
        })
    )

/** An ISO has no provisioned size or format of its own. */
export const finalizeUpload = async (
    kind: UploadKind,
    uuid: string,
    fileName: string
): Promise<UploadedDisk> => {
    const { data } = await apiFetch<DataResponse<any>>(
        routes[kind].finalize(uuid)
    )

    return {
        path: data.path,
        sha256: data.sha256,
        size: data.size,
        fileName: data.file_name ?? fileName,
        virtualSize: data.virtual_size ?? data.size,
        format: data.format ?? 'iso',
    }
}

export const cancelUpload = async (
    kind: UploadKind,
    uuid: string
): Promise<void> => {
    await apiFetch(routes[kind].cancel(uuid))
}

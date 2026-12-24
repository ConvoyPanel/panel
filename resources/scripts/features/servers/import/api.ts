import { joinNames } from '@/features/servers/flag-copy.ts'
import { isolate } from '@/utils/bidi.ts'
import GuestImportController from '@/wayfinder/actions/App/Http/Controllers/Admin/GuestImportController'
import { type MessageDescriptor, i18n } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import { queryOptions, useQuery } from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'

export type ImportableGuest = App.Data.Server.Import.ImportableGuestData
export type ImportableGuestList = App.Data.Server.Import.ImportableGuestListData
export type UnreachableScope = App.Data.Server.Import.UnreachableScopeData
export type ImportPreview = App.Data.Server.Import.GuestImportPreviewData
export type ImportAddress = App.Data.Server.Import.ImportAddressData
export type ImportDisk = App.Data.Server.Import.ImportDiskData
export type ImportRef = App.Data.Server.Import.ImportRefData
export type AddressVerdict = App.Enums.Server.AddressImportVerdict
export type ImportBlockReason = App.Enums.Server.ImportBlockReason

// GuestImportController is served under both the panel (`/api/admin`) and the
// Application token API (`/api/application`), so Wayfinder emits URI-keyed
// dictionaries instead of callables. The panel uses the admin route.
const indexRoute =
    GuestImportController.index['/api/admin/servers/import/guests']
const previewRoute =
    GuestImportController.show['/api/admin/servers/import/guests/{node}/{vmid}']
const importRoute =
    GuestImportController.store[
        '/api/admin/servers/import/guests/{node}/{vmid}'
    ]

/** spatie/laravel-data wraps nested collections in their own `data` key. */
const unwrap = <T>(value: unknown): T[] => {
    if (Array.isArray(value)) return value as T[]
    if (value && typeof value === 'object' && 'data' in value) {
        return ((value as { data: T[] }).data ?? []) as T[]
    }

    return []
}

const getImportableGuests = async (): Promise<ImportableGuestList> => {
    const { data } = await apiFetch<DataResponse<any>>(indexRoute())

    return {
        guests: unwrap<ImportableGuest>(data.guests),
        unreachable: unwrap<UnreachableScope>(data.unreachable),
        containerCount: data.containerCount ?? 0,
    }
}

const getImportPreview = async (
    nodeId: number,
    vmid: number
): Promise<ImportPreview> => {
    const { data } = await apiFetch<DataResponse<any>>(
        previewRoute([nodeId, vmid])
    )

    return {
        ...data,
        pools: unwrap<ImportRef>(data.pools),
        disks: unwrap<ImportDisk>(data.disks),
        addresses: unwrap<ImportAddress>(data.addresses).map(address => ({
            ...address,
            candidates: unwrap<ImportRef>(address.candidates),
        })),
        extraInterfaces: unwrap<string>(data.extraInterfaces),
    }
}

export const importQueries = {
    all: () => ['admin', 'servers', 'import'] as const,
    guests: () =>
        queryOptions({
            queryKey: [...importQueries.all(), 'guests'] as const,
            queryFn: getImportableGuests,
            // Every read is a live round trip to Proxmox, and the answer stops
            // being true the moment somebody deletes a VM in the PVE web UI.
            staleTime: 0,
        }),
    preview: (nodeId: number | null, vmid: number | null) =>
        queryOptions({
            queryKey: [
                ...importQueries.all(),
                'preview',
                nodeId,
                vmid,
            ] as const,
            queryFn: () => getImportPreview(nodeId!, vmid!),
            enabled: nodeId != null && vmid != null,
            // A guest that can't be read is reported at once. Three silent
            // retries kept Continue spinning for 12 seconds first.
            retry: false,
            staleTime: 0,
        }),
}

export const useImportableGuests = () => useQuery(importQueries.guests())

export const useImportPreview = (nodeId: number | null, vmid: number | null) =>
    useQuery(importQueries.preview(nodeId, vmid))

export interface ImportPayload {
    userId: number
    name: string
    hostname: string
    tags: string[]
    /** Bytes, or -1 for unmetered. */
    bandwidth: number
    /** Bytes per second, or null for uncapped. */
    speedLimit: number | null
    backupCount: number
    /** Bytes, or -1 for unlimited. */
    backupSize: number
    digest: string
    addresses: {
        ip: string
        decision: App.Enums.Server.AddressImportDecision
        addressBlockId?: number | null
    }[]
    removeInterfaces: string[]
}

/** Imports the guest and returns the new server's id. */
export const importGuest = async (
    nodeId: number,
    vmid: number,
    payload: ImportPayload
): Promise<number> => {
    const { data } = await apiFetch<DataResponse<{ id: number }>>(
        importRoute([nodeId, vmid]),
        {
            body: {
                user_id: payload.userId,
                name: payload.name,
                hostname: payload.hostname,
                tags: payload.tags,
                limits: {
                    bandwidth: payload.bandwidth,
                    speed_limit: payload.speedLimit,
                    backups: {
                        count: payload.backupCount,
                        size: payload.backupSize,
                    },
                },
                digest: payload.digest,
                addresses: payload.addresses.map(address => ({
                    ip: address.ip,
                    decision: address.decision,
                    address_block_id: address.addressBlockId ?? null,
                })),
                remove_interfaces: payload.removeInterfaces,
            },
        }
    )

    return data.id
}

/** The verdicts under which the server can take the address as it stands. */
export const claimsAddress = (verdict: AddressVerdict) =>
    verdict === 'claim' || verdict === 'mint' || verdict === 'already_held'

const LOCKS: Record<string, MessageDescriptor> = {
    'backup': msg`Backing up`,
    'clone': msg`Being cloned`,
    'create': msg`Being created`,
    'migrate': msg`Migrating`,
    'rollback': msg`Rolling back`,
    'snapshot': msg`Taking a snapshot`,
    'snapshot-delete': msg`Deleting a snapshot`,
    'suspending': msg`Suspending`,
    'suspended': msg({ message: 'Suspended', context: 'Proxmox lock' }),
}

/** Why a guest can't be imported, in a few words. */
export const describeBlockReason = (
    reason: ImportBlockReason,
    properties: Record<string, any> | null
): string => {
    switch (reason) {
        case 'locked':
            return properties?.lock in LOCKS
                ? i18n._(LOCKS[properties?.lock])
                : t`Locked by Proxmox`
        case 'template':
            return t`A template`
        case 'vmid_taken':
            return t`A server in Convoy has this VMID`
        case 'storage_unknown': {
            const { disk, storage } = properties ?? {}

            if (!storage) return t`A disk is on a storage Convoy doesn't know`

            return disk
                ? t`${disk} is on ${storage}, which Convoy doesn't know`
                : t`A disk is on ${storage}, which Convoy doesn't know`
        }
        case 'no_static_ip':
            return t`No static IP set in its cloud-init config`
    }
}

/** Why an address can't be claimed as it stands. */
export const describeOpenAddress = (
    address: ImportAddress,
    bridge: string | null
): string => {
    const block = isolate(address.block?.name ?? '')

    switch (address.verdict) {
        case 'ambiguous': {
            const blocks = joinNames(
                address.candidates.map(candidate => isolate(candidate.name))
            )

            return t`In ${blocks}`
        }
        case 'outside':
            return bridge
                ? t`Not in any block`
                : t`Remove it to import the guest without a network`
        case 'unreachable': {
            const pool = isolate(address.pool?.name ?? '')

            return bridge
                ? t`In ${block}, but ${pool} isn't attached to ${bridge}`
                : t`Remove it to import the guest without a network`
        }
        case 'conflict': {
            if (!address.holder) return t`Assigned to another server`

            const holder = isolate(address.holder.name)

            return t`Assigned to ${holder}`
        }
        case 'admin_reserved':
            return t`Reserved in ${block}`
        case 'system_reserved':
            return t`The network, broadcast or gateway address of ${block}`
        default:
            return ''
    }
}

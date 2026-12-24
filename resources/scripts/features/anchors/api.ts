import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    type QueryBuilderParams,
    withQueryBuilderParams,
} from '@/utils/http.ts'
import AnchorEnrollmentKeyController from '@/wayfinder/actions/App/Http/Controllers/Admin/AnchorEnrollmentKeyController'
import AnchorPanelKeyController from '@/wayfinder/actions/App/Http/Controllers/Admin/AnchorPanelKeyController'
import NodeController from '@/wayfinder/actions/App/Http/Controllers/Admin/Nodes/NodeController'
import RelayController from '@/wayfinder/actions/App/Http/Controllers/Admin/RelayController'
import { keepPreviousData, queryOptions, useQuery } from '@tanstack/react-query'
import type { z } from 'zod'

import { type DataResponse, type PaginatedResponse, apiFetch } from '@/lib/api'

import type {
    AnchorEnrollment,
    EnrollmentKey,
    PaginatedEnrollmentKeys,
    PaginatedRelays,
    PanelKey,
    Relay,
    enrollmentKeySchema,
    relaySchema,
} from './types'

/*
 * Enrollment keys and relays: the two ways an Anchor reaches the panel. A key
 * enrolls a host as a node; a relay is added first and then enrolled.
 *
 * NodeController is served under both /api/admin and /api/application, so
 * Wayfinder emits URI-keyed dicts -- reference the admin URI explicitly.
 */
const keys = {
    index: AnchorEnrollmentKeyController.index[
        '/api/admin/anchors/enrollment-keys'
    ],
    store: AnchorEnrollmentKeyController.store[
        '/api/admin/anchors/enrollment-keys'
    ],
    update: AnchorEnrollmentKeyController.update[
        '/api/admin/anchors/enrollment-keys/{enrollment_key}'
    ],
    revoke: AnchorEnrollmentKeyController.revoke[
        '/api/admin/anchors/enrollment-keys/{enrollment_key}/revoke'
    ],
    destroy:
        AnchorEnrollmentKeyController.destroy[
            '/api/admin/anchors/enrollment-keys/{enrollment_key}'
        ],
}

export type RelayQueryParams = QueryBuilderParams<'name'>

/* Enrollment keys ------------------------------------------------------- */

export const getEnrollmentKeys = async (): Promise<PaginatedEnrollmentKeys> => {
    // Newest first. One page of the most recent is what the settings page
    // shows: every visit to Add node issues a key, so the old ones are
    // expired.
    const response = await apiFetch<PaginatedResponse<EnrollmentKey>>(
        keys.index(),
        { params: { per_page: 100 } }
    )

    return { items: response.data, pagination: response.pagination }
}

export const enrollmentKeyQueries = {
    all: () => ['admin', 'anchor-enrollment-keys'] as const,
    list: () =>
        queryOptions({
            queryKey: enrollmentKeyQueries.all(),
            queryFn: getEnrollmentKeys,
            placeholderData: keepPreviousData,
        }),
}

export const useEnrollmentKeys = () => useQuery(enrollmentKeyQueries.list())

/**
 * `null` means unlimited / never expires, and has to be asked for by name --
 * omitting the field gives the safe shape instead.
 */
const optionalNumber = (value: string): number | null =>
    value === 'unlimited' || value === 'never' ? null : Number(value)

export const createEnrollmentKey = async (
    data: z.infer<typeof enrollmentKeySchema>
): Promise<EnrollmentKey> =>
    (
        await apiFetch<DataResponse<EnrollmentKey>>(keys.store(), {
            body: {
                name: data.name,
                mode: data.mode === 'any' ? null : data.mode,
                max_uses: optionalNumber(data.maxUses),
                expires_in_minutes: optionalNumber(data.expiresInMinutes),
                tags: data.tags ?? [],
            },
        })
    ).data

/** Changes the tags nodes get when they enroll with this key from now on. */
export const updateEnrollmentKeyTags = async (
    id: number,
    tags: string[]
): Promise<EnrollmentKey> =>
    (
        await apiFetch<DataResponse<EnrollmentKey>>(keys.update(id), {
            body: { tags },
        })
    ).data

export const revokeEnrollmentKey = async (id: number): Promise<EnrollmentKey> =>
    (await apiFetch<DataResponse<EnrollmentKey>>(keys.revoke(id))).data

export const deleteEnrollmentKey = async (id: number): Promise<void> => {
    await apiFetch(keys.destroy(id))
}

/* The panel's identity key --------------------------------------------- */

export const getPanelKey = async (): Promise<PanelKey> =>
    (
        await apiFetch<DataResponse<PanelKey>>(
            AnchorPanelKeyController.show['/api/admin/anchors/panel-key']()
        )
    ).data

export const panelKeyQueries = {
    all: () => ['admin', 'anchor-panel-key'] as const,
    detail: () =>
        queryOptions({
            queryKey: panelKeyQueries.all(),
            queryFn: getPanelKey,
            refetchInterval: 30_000,
        }),
}

export const usePanelKey = () => useQuery(panelKeyQueries.detail())

/* Relays ---------------------------------------------------------------- */

export const getRelays = async (
    params: RelayQueryParams
): Promise<PaginatedRelays> => {
    const response = await apiFetch<PaginatedResponse<Relay>>(
        RelayController.index['/api/admin/relays'](),
        { params: withQueryBuilderParams(params) }
    )

    return { items: response.data, pagination: response.pagination }
}

export const relayQueries = {
    all: () => ['admin', 'relays'] as const,
    list: (params: RelayQueryParams) =>
        queryOptions({
            queryKey: [...relayQueries.all(), params] as const,
            queryFn: () => getRelays(params),
            placeholderData: keepPreviousData,
            refetchInterval: 30_000,
        }),
}

export const useRelays = (params: RelayQueryParams = {}) =>
    useQuery({
        ...relayQueries.list(params),
        enabled: useAdminPermission('anchors.read'),
    })

const relayPayload = (data: z.infer<typeof relaySchema>) => ({
    name: data.name,
    public_url: data.publicUrl,
    panel_url_override:
        data.panelUrlOverride === '' ? null : data.panelUrlOverride,
})

export const createRelay = async (
    data: z.infer<typeof relaySchema>
): Promise<Relay> =>
    (
        await apiFetch<DataResponse<Relay>>(
            RelayController.store['/api/admin/relays'](),
            { body: relayPayload(data) }
        )
    ).data

export const updateRelay = async (
    id: number,
    data: z.infer<typeof relaySchema>
): Promise<Relay> =>
    (
        await apiFetch<DataResponse<Relay>>(
            RelayController.update['/api/admin/relays/{relay}'](id),
            { body: relayPayload(data) }
        )
    ).data

export const deleteRelay = async (id: number): Promise<void> => {
    await apiFetch(RelayController.destroy['/api/admin/relays/{relay}'](id))
}

export const createRelayEnrollment = async (
    id: number
): Promise<AnchorEnrollment> =>
    (
        await apiFetch<DataResponse<AnchorEnrollment>>(
            RelayController.enrollment['/api/admin/relays/{relay}/enrollment'](
                id
            )
        )
    ).data

/**
 * A fresh install command for the agent on an existing node.
 *
 * Serves both installing one where there has never been one (a node carried
 * over from v4) and re-keying one that is already there.
 */
export const createNodeAgentEnrollment = async (
    id: number
): Promise<AnchorEnrollment> =>
    (
        await apiFetch<DataResponse<AnchorEnrollment>>(
            NodeController.agentEnrollment[
                '/api/admin/nodes/{node}/agent/enrollment'
            ](id)
        )
    ).data

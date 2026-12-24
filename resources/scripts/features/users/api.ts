import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import type { UserInput } from '@/features/users/types.ts'
import type {
    AdminUser,
    AdminUserDetail,
    PaginatedAdminUsers,
} from '@/types/admin/user'
import { type QueryBuilderParams, withQueryBuilderParams } from '@/utils/http'
import UserController from '@/wayfinder/actions/App/Http/Controllers/Admin/UserController'
import { keepPreviousData, queryOptions, useQuery } from '@tanstack/react-query'

import { type DataResponse, type PaginatedResponse, apiFetch } from '@/lib/api'
import { queryClient } from '@/lib/query-client.ts'
import {
    rawDataToAdminUser,
    rawDataToAdminUserDetail,
} from '@/lib/transformers/admin/user.ts'

export type UserQueryParams = QueryBuilderParams<
    '*' | 'name' | 'email' | 'id' | 'type' | 'adminRoleId',
    | 'id'
    | 'name'
    | 'email'
    | 'type'
    | 'isRootAdmin'
    | 'serversCount'
    | 'createdAt'
>

// UserController is served under both the panel (`/api/admin`) and Application
// (`/api/application`) prefixes, so Wayfinder emits URI-keyed dictionaries —
// reference the admin route explicitly.
const indexRoute = UserController.index['/api/admin/users']
const showRoute = UserController.show['/api/admin/users/{user}']
const storeRoute = UserController.store['/api/admin/users']
const updateRoute = UserController.update['/api/admin/users/{user}']
const destroyRoute = UserController.destroy['/api/admin/users/{user}']
const inviteRoute = UserController.invite['/api/admin/users/{user}/invite']
const revokeInviteRoute =
    UserController.revokeInvite['/api/admin/users/{user}/invite']
const suspendRoute = UserController.suspend['/api/admin/users/{user}/suspend']
const unsuspendRoute =
    UserController.unsuspend['/api/admin/users/{user}/unsuspend']
const signInRoute =
    UserController.getSSOToken['/api/admin/users/{user}/generate-sso-token']

export const getUsers = async (
    params: UserQueryParams
): Promise<PaginatedAdminUsers> => {
    const res = await apiFetch<PaginatedResponse<AdminUser>>(indexRoute(), {
        params: withQueryBuilderParams(params),
    })

    return { items: res.data, pagination: res.pagination }
}

/**
 * The detail payload, which carries the resource totals and credential counts the list omits.
 * Assignable wherever an `AdminUser` is expected, so the pickers and the edit dialog take it as-is.
 */
const getUser = async (id: number): Promise<AdminUserDetail> =>
    rawDataToAdminUserDetail(
        (await apiFetch<DataResponse<unknown>>(showRoute(id))).data
    )

/**
 * The panel speaks camelCase and the API speaks snake_case, and a blank password on an edit means
 * "keep the current one" — the request drops it rather than sending an empty string.
 */
const payload = ({
    name,
    email,
    type,
    adminRoleId,
    externalId,
    password,
}: UserInput) => ({
    name,
    email,
    type,
    external_id: externalId === '' ? null : externalId,
    // `''` is the select's "no admin access", which the API takes as null. The endpoint also
    // takes an `is_root_admin` boolean, for external callers.
    admin_role_id: adminRoleId === '' ? null : Number(adminRoleId),
    ...(password === '' ? {} : { password }),
})

export type UserInvite = App.Data.User.UserInviteData

/**
 * Creating with a blank password invites the account instead, and the response carries the link.
 * It comes back even when the panel also emailed it: mail is not proof of delivery, and an
 * install with no relay has to be able to hand the link over some other way.
 */
export const createUser = async (
    input: UserInput
): Promise<{ user: AdminUser; invite: UserInvite | null }> => {
    const response = await apiFetch<
        DataResponse<unknown> & { meta?: { invite: UserInvite } }
    >(storeRoute(), { body: payload(input) })

    return {
        user: rawDataToAdminUser(response.data),
        invite: response.meta?.invite ?? null,
    }
}

export const updateUser = async (
    id: number,
    input: UserInput
): Promise<AdminUser> =>
    rawDataToAdminUser(
        (
            await apiFetch<DataResponse<unknown>>(updateRoute(id), {
                body: payload(input),
            })
        ).data
    )

export const deleteUser = async (id: number): Promise<void> => {
    await apiFetch(destroyRoute(id))
}

/**
 * Issues a new invite link and emails it when mail is set up. The previous
 * link stops working.
 */
export const sendInvite = async (id: number): Promise<UserInvite> =>
    (await apiFetch<DataResponse<UserInvite>>(inviteRoute(id))).data

export const revokeInvite = async (id: number): Promise<void> => {
    await apiFetch(revokeInviteRoute(id))
}

/** A server whose node didn't take the account's suspension, or its lifting. */
export interface SuspensionFailure {
    id: number
    uuid: string
    name: string
}

/**
 * Suspends the account and the servers it owns, or lifts both. Servers whose
 * node didn't answer come back in `failedServers`, as they were.
 */
export const setUserSuspended = async (
    id: number,
    suspended: boolean
): Promise<{ user: AdminUser; failedServers: SuspensionFailure[] }> => {
    const response = await apiFetch<
        DataResponse<unknown> & {
            meta: { failedServers: SuspensionFailure[] }
        }
    >((suspended ? suspendRoute : unsuspendRoute)(id))

    return {
        user: rawDataToAdminUser(response.data),
        failedServers: response.meta.failedServers,
    }
}

/**
 * A single-use link that signs the browser in as this account. Following it
 * ends the current session.
 */
export const getSignInLink = async (id: number): Promise<string> =>
    (await apiFetch<DataResponse<App.Data.Auth.SSOTokenData>>(signInRoute(id)))
        .data.link

export const userQueries = {
    all: () => ['admin', 'users'] as const,
    lists: () => [...userQueries.all(), 'list'] as const,
    list: (params: UserQueryParams) =>
        queryOptions({
            queryKey: [...userQueries.lists(), params] as const,
            queryFn: () => getUsers(params),
            placeholderData: keepPreviousData,
        }),
    details: () => [...userQueries.all(), 'detail'] as const,
    detail: (id: number | null | undefined) =>
        queryOptions({
            queryKey: [...userQueries.details(), id] as const,
            queryFn: () => getUser(id!),
            enabled: id != null,
        }),
}

export const useUsers = (params: UserQueryParams) =>
    useQuery(userQueries.list(params))

export const useUser = (id: number | null) =>
    useQuery({
        ...userQueries.detail(id),
        enabled: useAdminPermission('users.read') && id !== null,
    })

/** Loads the user before its page renders, so a 404 can become the not-found page. */
export const preloadUser = (id: number) =>
    queryClient.ensureQueryData(userQueries.detail(id))

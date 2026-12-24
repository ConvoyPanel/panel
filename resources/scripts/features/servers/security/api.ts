import { refreshServer } from '@/features/servers/detail/api.ts'
import type { PortForwardSettings } from '@/features/servers/port-forwards/api.ts'
import { serverPassword } from '@/utils/validation.ts'
import HostKeyController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/HostKeyController'
import SettingsController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/SettingsController'
import { t } from '@lingui/core/macro'
import { queryOptions, useQuery } from '@tanstack/react-query'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'

export type ServerSecuritySettings = App.Data.Server.ServerSecuritySettingsData

/**
 * The SSH keys cloud-init gives the server (full OpenSSH public-key strings), and the account it
 * gives them and the password to. `username` is null when only the guest knows which that is.
 */
export const getServerSecuritySettings = async (
    uuid: string
): Promise<ServerSecuritySettings> => {
    const { data } = await apiFetch<DataResponse<ServerSecuritySettings>>(
        SettingsController.getAuthSettings(uuid)
    )

    return data
}

/**
 * Replaces the server's authorized key set (the backend takes the full newline-joined list).
 * Resolves to whether the new keys work already and the removed ones are gone from the guest,
 * each null when there were none.
 */
export const updateServerSSHKeys = async (
    uuid: string,
    keys: string[]
): Promise<App.Data.Server.ServerSshKeysChangeData> => {
    const { data } = await apiFetch<
        DataResponse<App.Data.Server.ServerSshKeysChangeData>
    >(SettingsController.updateAuthSettings(uuid), {
        body: { type: 'ssh_keys', ssh_keys: keys.join('\n') },
    })

    await refreshServer(uuid)

    return data
}

export const passwordSchema = z
    .object({
        password: serverPassword(),
        passwordConfirmation: z
            .string()
            .min(1, { error: () => t`Confirm the password` }),
    })
    .refine(data => data.password === data.passwordConfirmation, {
        error: () => t`Passwords don't match`,
        path: ['passwordConfirmation'],
    })

export type PasswordInput = z.infer<typeof passwordSchema>

/**
 * Sets the guest's password. Resolves to whether the guest already has it (`ServerPasswordChangeData`):
 * a running guest gets it through its agent, anything else at its next boot.
 */
export const updateServerPassword = async (
    uuid: string,
    password: string
): Promise<boolean> => {
    const { data } = await apiFetch<DataResponse<{ isApplied: boolean }>>(
        SettingsController.updateAuthSettings(uuid),
        { body: { type: 'password', password } }
    )

    await refreshServer(uuid)

    return data.isApplied
}

export const serverSSHKeyQueries = {
    all: (uuid: string) => ['servers', uuid, 'ssh-keys'] as const,
    detail: (uuid: string) =>
        queryOptions({
            queryKey: serverSSHKeyQueries.all(uuid),
            queryFn: () => getServerSecuritySettings(uuid),
        }),
}

export const useServerSSHKeys = (uuid: string) =>
    useQuery({
        ...serverSSHKeyQueries.detail(uuid),
        select: settings => settings.sshKeys,
    })

/** The account the server's password and SSH keys go to. */
export const useServerLoginAccount = (uuid: string) =>
    useQuery({
        ...serverSSHKeyQueries.detail(uuid),
        select: settings => settings.username,
    })

/** Splits a `<algorithm> <base64> [comment]` key into its algorithm and (optional) comment. */
export const describeSSHKey = (
    key: string
): { algorithm: string; comment: string | null } => {
    const [algorithm, , ...rest] = key.trim().split(/\s+/)
    return {
        algorithm: algorithm ?? 'ssh-key',
        comment: rest.length ? rest.join(' ') : null,
    }
}

export type ServerHostKeys = App.Data.Server.ServerHostKeysData
export type ServerHostKey = App.Data.Server.ServerHostKeyData

/**
 * The guest's SSH host keys, read through its agent. A guest that can't be read still answers:
 * `failure` says why, and the keys are the ones from the last read that worked.
 */
export const getServerHostKeys = async (
    uuid: string
): Promise<ServerHostKeys> => {
    const { data } = await apiFetch<DataResponse<ServerHostKeys>>(
        HostKeyController(uuid)
    )

    return data
}

export const serverHostKeyQueries = {
    all: (uuid: string) => ['servers', uuid, 'host-keys'] as const,
    detail: (uuid: string) =>
        queryOptions({
            queryKey: serverHostKeyQueries.all(uuid),
            queryFn: () => getServerHostKeys(uuid),
            // Each read is three file reads through Proxmox and the guest
            // agent, and host keys change about never.
            staleTime: 60_000,
        }),
}

export const useServerHostKeys = (uuid: string) =>
    useQuery(serverHostKeyQueries.detail(uuid))

/**
 * The addresses SSH connects to, as `known_hosts` writes them. Behind port
 * forwarding the server's own address is only its private one, so a forward to
 * port 22 takes its place, in the `[host]:port` form SSH looks up for any other
 * port.
 */
export const knownHostsAddresses = (
    addresses: string[],
    settings: PortForwardSettings | undefined
): string[] => {
    const { publicAddress, privateAddress, forwards = [] } = settings ?? {}
    const forwarded = publicAddress
        ? forwards
              .filter(
                  forward =>
                      forward.privatePort === 22 && forward.protocol !== 'udp'
              )
              .map(({ publicPort }) =>
                  publicPort === 22
                      ? publicAddress
                      : `[${publicAddress}]:${publicPort}`
              )
        : []

    if (forwarded.length === 0) return addresses

    return [
        ...forwarded,
        ...addresses.filter(address => address !== privateAddress),
    ]
}

/**
 * `known_hosts` lines for the keys: every address of the server in one comma-separated host
 * field, so pasting them trusts the server before the first connection.
 */
export const knownHostsLines = (
    addresses: string[],
    keys: ServerHostKey[]
): string =>
    keys.map(key => `${addresses.join(',')} ${key.publicKey}`).join('\n')

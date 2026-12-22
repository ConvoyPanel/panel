import type { PortForwardSettings } from '@/features/servers/port-forwards/api.ts'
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
 * Resolves to whether the keys that were taken off are gone from the guest, or null when none was.
 */
export const updateServerSSHKeys = async (
    uuid: string,
    keys: string[]
): Promise<boolean | null> => {
    const { data } = await apiFetch<
        DataResponse<App.Data.Server.ServerSshKeysChangeData>
    >(SettingsController.updateAuthSettings(uuid), {
        body: { type: 'ssh_keys', ssh_keys: keys.join('\n') },
    })

    return data.isRemovedFromGuest
}

/**
 * Mirrors UpdateAuthSettingsRequest's `password` rules — length, then App\Rules\Password
 * (composition) and App\Rules\USKeyboardCharacters (printable ASCII). Only the length half
 * was mirrored before, so every rejection the composition rule made came back from the
 * server as the raw `validation.password.default` key.
 *
 * Deliberately unlike the account password (utils/password.ts), which follows NIST and
 * imposes no composition rules: this one is handed to the guest OS via cloud-init, whose
 * own policy is what these rules exist to satisfy.
 */
export const passwordSchema = z
    .object({
        password: z
            .string()
            .min(8, { error: () => t`Password must be at least 8 characters` })
            .max(191, {
                error: () => t`Password must be at most 191 characters`,
            })
            .regex(/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9])(?=.*[!@#$%^&*])/, {
                error: () =>
                    t`Password must contain 1 uppercase, 1 lowercase, 1 number and 1 special character`,
            })
            // The guest gets this password through cloud-init and types it at a console,
            // so it has to stay on the keys a US layout actually has.
            .regex(/^[\x20-\x7E]*$/, {
                error: () =>
                    t`Password must only contain characters from the US keyboard`,
            }),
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
 * a running Windows guest gets it through the guest agent, anything else at its next boot.
 */
export const updateServerPassword = async (
    uuid: string,
    password: string
): Promise<boolean> => {
    const { data } = await apiFetch<DataResponse<{ isApplied: boolean }>>(
        SettingsController.updateAuthSettings(uuid),
        { body: { type: 'password', password } }
    )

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

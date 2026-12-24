import AdminPortForwardController from '@/wayfinder/actions/App/Http/Controllers/Admin/Servers/PortForwardController'
import PortForwardController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/PortForwardController'
import type { MessageDescriptor } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import { queryOptions, useQuery } from '@tanstack/react-query'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'

export type PortForwardProtocol = 'tcp' | 'udp' | 'both'

export const protocolLabels: Record<PortForwardProtocol, MessageDescriptor> = {
    tcp: msg`TCP`,
    udp: msg`UDP`,
    both: msg`TCP and UDP`,
}

export interface PortForward {
    id: number
    protocol: PortForwardProtocol
    publicPort: number
    privatePort: number
    description: string | null
    /** The node left it out, so it doesn't work. */
    isRefused: boolean
    /** What the node said, for administrators. */
    refusedReason: string | null
}

export type PortForwardUnavailableReason =
    | 'not-enabled'
    | 'no-agent'
    | 'no-address'

export interface PortForwardSettings {
    unavailableReason: PortForwardUnavailableReason | null
    rangeStart: number | null
    rangeEnd: number | null
    /** Forwards this server may have; null for no cap. */
    limit: number | null
    publicAddress: string | null
    privateAddress: string | null
    forwards: PortForward[]
}

const optionalPort = z.preprocess(
    value => (value === '' || value == null ? null : value),
    z.coerce.number().int().min(1).max(65535).nullable()
)

export const portForwardSchema = z.object({
    protocol: z.enum(['tcp', 'udp', 'both']),
    /** Left empty, the panel picks the first free port. */
    publicPort: optionalPort,
    privatePort: z.coerce
        .number({ error: () => t`Enter a port.` })
        .int()
        .min(1)
        .max(65535),
    description: z.string().max(191),
})

export type PortForwardInput = z.infer<typeof portForwardSchema>

/** Who is asking: the client API answers the server's owner and who runs it. */
export type PortForwardSource = 'client' | 'admin'

const getSettings = async (
    server: string,
    source: PortForwardSource
): Promise<PortForwardSettings> =>
    (
        await apiFetch<DataResponse<PortForwardSettings>>(
            source === 'admin'
                ? AdminPortForwardController.index[
                      '/api/admin/servers/{server}/port-forwards'
                  ](server)
                : PortForwardController.index(server)
        )
    ).data

export const portForwardQueries = {
    all: (server: string) => ['servers', server, 'port-forwards'] as const,
    settings: (server: string, source: PortForwardSource = 'client') =>
        queryOptions({
            queryKey: portForwardQueries.all(server),
            queryFn: () => getSettings(server, source),
        }),
}

export const usePortForwards = (
    server: string,
    enabled = true,
    source?: PortForwardSource
) => useQuery({ ...portForwardQueries.settings(server, source), enabled })

const body = (input: PortForwardInput) => ({
    protocol: input.protocol,
    public_port: input.publicPort,
    private_port: input.privatePort,
    description: input.description || null,
})

export const createPortForward = async (
    server: string,
    input: PortForwardInput
): Promise<PortForward> =>
    (
        await apiFetch<DataResponse<PortForward>>(
            PortForwardController.store(server),
            { body: body(input) }
        )
    ).data

export const updatePortForward = async (
    server: string,
    id: number,
    input: PortForwardInput
): Promise<PortForward> =>
    (
        await apiFetch<DataResponse<PortForward>>(
            PortForwardController.update({ server, port_forward: id }),
            { body: body(input) }
        )
    ).data

export const deletePortForward = async (
    server: string,
    id: number
): Promise<void> => {
    await apiFetch(PortForwardController.destroy({ server, port_forward: id }))
}

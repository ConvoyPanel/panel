import type { Server } from '@/types/server.ts'

/**
 * What an address, or an address and port, was before the server's last move.
 * Undefined when it's the same or the notice about it was dismissed.
 */
export const formerly = (
    server: Server | undefined,
    value: string
): string | undefined => {
    const change = server?.addressChange
    if (!change) return undefined

    return [...change.addresses, ...change.ports].find(({ to }) => to === value)
        ?.from
}

import SessionRecordController from '@/wayfinder/actions/App/Http/Controllers/Client/Account/SessionRecordController'
import { t } from '@lingui/core/macro'
import { queryOptions, useQuery } from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'

export interface Session {
    id: number
    ipAddress: string | null
    device: string
    deviceKind: DeviceKind
    lastActiveAt: Date
    isCurrent: boolean
    /** Staff in this account. Its owner isn't told on which device or where. */
    isStaff: boolean
}

type DeviceKind = 'phone' | 'tablet' | 'computer'

/**
 * Best-effort "Browser on OS" label from a user-agent string, for display only.
 * The order matters: every browser on an iPhone names Safari and "like Mac OS X",
 * and Chrome and Edge name each other.
 */
export const describeDevice = (
    userAgent: string | null
): { label: string; kind: DeviceKind } => {
    if (!userAgent) return { label: t`Unknown device`, kind: 'computer' }

    const browser = /Edg/.test(userAgent)
        ? 'Edge'
        : /OPR|Opera|OPiOS|OPT\//.test(userAgent)
          ? 'Opera'
          : /Firefox|FxiOS/.test(userAgent)
            ? 'Firefox'
            : /Chrome|CriOS/.test(userAgent)
              ? 'Chrome'
              : /Safari/.test(userAgent)
                ? 'Safari'
                : t`Browser`

    const [os, kind] = (
        /iPhone|iPod/.test(userAgent)
            ? ['iPhone', 'phone']
            : /iPad/.test(userAgent)
              ? ['iPad', 'tablet']
              : /Android/.test(userAgent)
                ? ['Android', /Mobile/.test(userAgent) ? 'phone' : 'tablet']
                : /Windows/.test(userAgent)
                  ? ['Windows', 'computer']
                  : /Mac OS X|Macintosh/.test(userAgent)
                    ? ['macOS', 'computer']
                    : /Linux/.test(userAgent)
                      ? ['Linux', 'computer']
                      : [null, 'computer']
    ) as [string | null, DeviceKind]

    return { label: os ? t`${browser} on ${os}` : browser, kind }
}

export const rawDataToSession = (
    data: App.Data.User.SessionRecordData
): Session => {
    const { label, kind } = describeDevice(data.userAgent)

    return {
        id: data.id,
        ipAddress: data.ipAddress,
        device: data.isStaff && !data.userAgent ? t`Staff` : label,
        deviceKind: kind,
        lastActiveAt: new Date(data.lastActiveAt),
        isCurrent: data.isCurrent,
        isStaff: data.isStaff,
    }
}

export const getSessions = async (): Promise<Session[]> => {
    const { data } = await apiFetch<
        DataResponse<App.Data.User.SessionRecordData[]>
    >(SessionRecordController.index())

    return data.map(rawDataToSession)
}

export const revokeSession = async (id: number): Promise<void> => {
    await apiFetch(SessionRecordController.destroy(id))
}

/** Signs out every session but this one. */
export const revokeOtherSessions = async (): Promise<void> => {
    await apiFetch(SessionRecordController.destroyOthers())
}

export const sessionQueries = {
    all: () => ['account', 'sessions'] as const,
    list: () =>
        queryOptions({ queryKey: sessionQueries.all(), queryFn: getSessions }),
}

export const useSessions = () => useQuery(sessionQueries.list())

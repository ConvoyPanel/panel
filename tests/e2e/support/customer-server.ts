import type { Page } from '@playwright/test'

import { getData, readJson } from './api'
import { LIMITS_SERVER } from './users'

/** The plain user's server. Signed in as them, its pages are a customer's. */
export const customerServer = async (
    page: Page
): Promise<{ uuid: string; uuidShort: string; name: string }> => {
    const servers = await getData<
        { uuid: string; uuidShort: string; name: string }[]
    >(page, '/api/client/v1/servers')
    const server = servers.find(item => item.name === LIMITS_SERVER)
    if (!server) throw new Error(`No ${LIMITS_SERVER}; did the seeder run?`)

    return server
}

interface State {
    powerState?: 'running' | 'stopped'
    uptime?: number
    pendingPowerAction?: { command: string; requestedAt: string } | null
    lastPowerAction?: {
        command: string
        requestedAt: string
        ok: boolean
        exitStatus: string | null
    } | null
}

/** Its node isn't a real one, so its live state is answered here. */
export const mockState = async (page: Page, state: () => State) => {
    await page.route('**/api/client/v1/servers/*/state', route =>
        route.fulfill({
            json: {
                data: {
                    powerState: 'running',
                    cpuUsed: 0.1,
                    memoryTotal: 1024 ** 3,
                    memoryUsed: 1024 ** 3 / 4,
                    uptime: 300,
                    pendingPowerAction: null,
                    lastPowerAction: null,
                    diskRead: 0,
                    diskWrite: 0,
                    netIn: 0,
                    netOut: 0,
                    ...state(),
                },
            },
        })
    )
}

/** The rest of the server, with some fields changed. */
export const patchServer = async (
    page: Page,
    patch: () => Record<string, unknown>
) => {
    await page.route(/\/api\/client\/v1\/servers\/[\w-]+$/, async route => {
        const response = await route.fetch()
        const { data } = await readJson(response)
        const { limits, ...rest } = patch()
        await route.fulfill({
            json: {
                data: {
                    ...data,
                    ...rest,
                    limits: { ...data.limits, ...(limits as object) },
                },
            },
        })
    })
}

import { Page, expect, test } from '@playwright/test'

import { readJson } from './support/api'
import { LIMITS_SERVER, storageState } from './support/users'

test.use({ storageState: storageState('user') })

const firewallRule = {
    position: 0,
    direction: 'in',
    action: 'ACCEPT',
    isEnabled: true,
    macro: null,
    protocol: 'tcp',
    sourceAddress: null,
    destinationAddress: null,
    sourcePort: null,
    destinationPort: '22',
    icmpType: null,
    interface: null,
    logLevel: null,
    comment: null,
    digest: null,
}

/** What the server's node would answer. There is none behind the suite. */
const answers: [RegExp, unknown][] = [
    [
        /\/firewall\/options$/,
        {
            isEnabled: true,
            hasIpFilter: true,
            inboundPolicy: 'DROP',
            outboundPolicy: 'ACCEPT',
            inboundLogLevel: 'nolog',
            outboundLogLevel: 'nolog',
            digest: null,
            isEnforced: true,
        },
    ],
    [/\/firewall\/rules$/, [firewallRule]],
    [/\/firewall\/(policies|refs|macros|log)$/, []],
    [/\/settings\/auth$/, { sshKeys: [], username: 'debian' }],
    [
        /\/host-keys$/,
        {
            keys: ['ED25519', 'ECDSA', 'RSA'].map(type => ({
                type,
                fingerprint:
                    'SHA256:2vYkYw3rJ0hVwqkY2oVb0a9jQ1m4uQ8d0iZf1k7e5sE',
                publicKey: `ssh-${type.toLowerCase()} AAAA`,
            })),
            fetchedAt: new Date().toISOString(),
            failure: null,
        },
    ],
]

/** Opens a server page with every answer held back, each a little longer. */
const openSlowly = async (page: Page, path: string) => {
    const { data } = await readJson(
        await page.request.get('/api/client/v1/servers')
    )
    const server = data.find(
        (item: { name: string }) => item.name === LIMITS_SERVER
    )

    await page.addInitScript(() => {
        const shifts: { value: number; what: string }[] = []
        Object.assign(window, { shifts })

        new PerformanceObserver(list => {
            for (const entry of list.getEntries() as (PerformanceEntry & {
                value: number
                sources: {
                    node: Element | null
                    previousRect: DOMRect
                    currentRect: DOMRect
                }[]
            })[]) {
                shifts.push({
                    value: entry.value,
                    what: entry.sources
                        .map(
                            ({ node, previousRect, currentRect }) =>
                                `${node?.textContent?.slice(0, 40)}: ${previousRect.top} to ${currentRect.top}`
                        )
                        .join('; '),
                })
            }
        }).observe({ type: 'layout-shift', buffered: true })
    })

    let held = 300
    await page.route(/\/api\/client\/v1\/servers\/[^/]+\/.+/, async route => {
        const path = new URL(route.request().url()).pathname
        const answer = answers.find(([url]) => url.test(path))
        held += 60
        await new Promise(resolve => setTimeout(resolve, held))
        await (answer
            ? route.fulfill({ json: { data: answer[1] } })
            : route.fallback())
    })

    // The server's node has no backup storage, which has a page of its own.
    await page.route(`**/api/client/v1/servers/${server.uuid}`, async route => {
        const response = await route.fetch()
        const { data } = await readJson(response)

        await route.fulfill({
            json: {
                data: { ...data, hasBackupStorage: true },
            },
        })
    })

    await page.goto(`/servers/${server.uuid}${path}`)
    await page.waitForLoadState('networkidle')
}

const expectNothingMoved = async (page: Page) => {
    const shifts = await page.evaluate(
        () =>
            (
                window as unknown as {
                    shifts: { value: number; what: string }[]
                }
            ).shifts
    )

    expect(shifts.filter(({ value }) => value > 0.005)).toEqual([])
}

const phone = { width: 390, height: 844 }

for (const [name, path, title] of [
    ['Backups', '/backups', 'Schedules'],
    ['Firewall', '/firewall', 'Inbound'],
    ['Security', '/security', 'Host keys'],
    ['Rebuild', '/rebuild', 'Confirm password'],
    ['Overview', '', 'Created'],
]) {
    test(`${name} keeps its cards in place while they load`, async ({
        page,
    }) => {
        await openSlowly(page, path)
        await expect(
            page.getByText(title).filter({ visible: true }).first()
        ).toBeVisible()
        await expectNothingMoved(page)
    })

    test(`${name} keeps its cards in place on a phone`, async ({ page }) => {
        await page.setViewportSize(phone)
        await openSlowly(page, path)
        await expect(
            page.getByText(title).filter({ visible: true }).first()
        ).toBeVisible()
        await expectNothingMoved(page)
    })
}

test('another range keeps the old graphs until it has its own', async ({
    page,
}) => {
    const { data } = await readJson(
        await page.request.get('/api/client/v1/servers')
    )
    const { uuid } = data.find(
        (item: { name: string }) => item.name === LIMITS_SERVER
    )

    let answer = () => {}
    const asked = new Promise<void>(resolve => (answer = resolve))
    await page.route(
        `**/api/client/v1/servers/${uuid}/statistics?*`,
        async route => {
            const isDay = route.request().url().includes('from=day')
            if (isDay) await asked

            await route.fulfill({
                json: {
                    data: Array.from({ length: 60 }, (_, index) => ({
                        cpuUsed: isDay ? 0.5 : 0.1,
                        memoryUsed: 2 ** 30,
                        network: { in: 1000, out: 1000 },
                        disk: { read: 1000, write: 1000 },
                        timestamp: new Date(
                            Date.now() - (60 - index) * 60_000
                        ).toISOString(),
                    })),
                },
            })
        }
    )
    await page.goto(`/servers/${uuid}/graphs`)

    const plots = page.locator('main svg path[d]').filter({ visible: true })
    const range = (name: string) =>
        page.getByRole('main').getByRole('button', { name, exact: true })
    const dimmed = page.locator('main .opacity-50')

    await range('1h').click()
    await expect(plots.first()).toBeVisible()
    await expect(dimmed).toHaveCount(0)

    await range('24h').click()
    await expect(dimmed.first()).toBeVisible()
    await expect(plots.first()).toBeVisible()

    answer()
    await expect(dimmed).toHaveCount(0)
    await expect(plots.first()).toBeVisible()
})

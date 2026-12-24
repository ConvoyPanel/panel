import { Page, devices, expect, test } from '@playwright/test'

import { readJson } from './support/api'
import { LIMITS_SERVER, storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

// The list was read once: a new server said Installing until the page was
// reloaded, long after it was up.
test('a server that is installing turns Running by itself', async ({
    page,
}) => {
    let lifecycle = 'installing'
    await page.route(
        url => url.pathname === '/api/admin/servers',
        async route => {
            const response = await route.fetch()
            const body = await readJson(response)

            await route.fulfill({
                response,
                json: {
                    ...body,
                    data: body.data.map((server: { name: string }) =>
                        server.name === LIMITS_SERVER
                            ? { ...server, lifecycle, powerState: 'running' }
                            : { ...server, lifecycle: 'ready' }
                    ),
                },
            })
        }
    )

    await page.goto(`/admin/servers?query=${encodeURIComponent(LIMITS_SERVER)}`)
    const row = page.getByRole('row', { name: new RegExp(LIMITS_SERVER) })
    await expect(row).toContainText('Installing')

    lifecycle = 'ready'
    // Five seconds between two looks.
    await expect(row).toContainText('Running', { timeout: 10_000 })
})

const SHORT = '2001:db8:10:42…e7d7'
const LONG = '2001:db8:10:42:be24:11ff:fef0:e7d7'

/** Gives the first servers of the list these addresses, and all of them an owner. */
const withAddresses = (page: Page, ...lists: object[][]) =>
    page.route(
        url => url.pathname === '/api/admin/servers',
        async route => {
            if (route.request().method() !== 'GET') return route.fallback()

            const response = await route.fetch()
            const body = await readJson(response)
            const [server] = body.data

            await route.fulfill({
                response,
                json: {
                    ...body,
                    data: lists.map((addresses, index) => ({
                        ...server,
                        id: server.id + index,
                        uuid: crypto.randomUUID(),
                        name: `list-${index}`,
                        hostname: `list-${index}`,
                        lifecycle: 'ready',
                        suspendedAt: null,
                        powerState: 'running',
                        address: (addresses[0] as { value: string }).value,
                        addresses,
                    })),
                },
            })
        }
    )

const address = (kind: string, value: string, port: number | null = null) => ({
    kind,
    value,
    port,
    protocol: kind === 'forward' ? 'tcp' : null,
})

test.describe('addresses', () => {
    test.use({ permissions: ['clipboard-read', 'clipboard-write'] })

    test('a long IPv6 address is shortened, and copied whole', async ({
        page,
    }) => {
        await withAddresses(page, [address('public', LONG)])
        await page.goto('/admin/servers')

        const cell = page.getByRole('row', { name: /list-0/ })
        await expect(cell).toContainText(SHORT)
        await cell.getByText(SHORT).click()
        expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(
            LONG
        )
    })

    test('the others open from the keyboard', async ({ page }) => {
        await withAddresses(page, [
            address('forward', '203.0.113.9:22014', 22),
            address('private', '10.60.0.14'),
            address('public', LONG),
        ])
        await page.goto('/admin/servers')

        await page.getByRole('button', { name: '+2 more addresses' }).focus()
        await page.keyboard.press('Enter')
        const all = page.getByRole('dialog', { name: 'Addresses' })
        await expect(all.getByRole('listitem')).toHaveText([
            /203\.0\.113\.9:22014.*Port 22/,
            /10\.60\.0\.14.*Private/,
            new RegExp(`${LONG}.*IPv6`),
        ])
        await all.getByRole('button', { name: `Copy ${LONG}` }).click()
        expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(
            LONG
        )
    })

    test.describe('on a phone', () => {
        const { defaultBrowserType: _, ...phone } = devices['iPhone SE']
        test.use(phone)

        test('a row has the address, and says once how the server is', async ({
            page,
        }) => {
            await withAddresses(page, [
                address('public', LONG),
                address('public', '198.51.100.18'),
            ])
            await page.goto('/admin/servers')

            const row = page.getByRole('listitem').filter({ hasText: 'list-0' })
            await expect(row).toContainText('Running')
            await expect(row).not.toContainText('Ready')
            await row.getByRole('button', { name: '+1 more address' }).tap()

            const all = page.getByRole('dialog', { name: 'Addresses' })
            await expect(all).toContainText('198.51.100.18')
            const { x, width } = (await all.boundingBox())!
            expect(x).toBeGreaterThanOrEqual(0)
            expect(x + width).toBeLessThanOrEqual(page.viewportSize()!.width)
        })
    })
})

test('the list is narrowed to an owner and a node', async ({ page }) => {
    await page.goto('/admin/servers')

    for (const [label, param] of [
        ['Owner', 'owner'],
        ['Node', 'node'],
    ] as const) {
        const filter = param === 'owner' ? 'user_id' : 'node_id'
        const asked = page.waitForRequest(request =>
            new URL(request.url()).searchParams.has(`filter[${filter}][]`)
        )
        await page
            .getByRole('button', { name: label, exact: true })
            .first()
            .click()
        await page.getByRole('option').first().click()
        await asked
        await page.keyboard.press('Escape')
        await expect(page.getByRole('option')).toHaveCount(0)
        await expect(page).toHaveURL(new RegExp(`${param}=`))
    }
})

test('suspending several servers names them', async ({ page }) => {
    const suspended: string[] = []
    await withAddresses(
        page,
        [address('public', '198.51.100.18')],
        [address('public', '198.51.100.19')]
    )
    await page.route(
        /\/api\/admin\/servers\/[^/]+\/settings\/suspend$/,
        route => {
            suspended.push(route.request().url())

            return route.fulfill({ status: 204 })
        }
    )
    await page.goto('/admin/servers')
    await page.getByRole('checkbox', { name: /list-0/ }).click()
    await page.getByRole('checkbox', { name: /list-1/ }).click()
    await page.getByRole('button', { name: 'Suspend', exact: true }).click()

    const question = page.getByRole('alertdialog', {
        name: 'Suspend 2 servers?',
    })
    await expect(question).toContainText(/list-0\W+and\W+list-1/)
    await question.getByRole('button', { name: 'Suspend' }).click()
    await expect(page.getByText('Suspended 2 servers')).toBeVisible()
    expect(suspended).toHaveLength(2)
    await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test.describe('as the owner', () => {
    test.use({ storageState: storageState('user') })

    test('a 1.5 GiB server says so in its owner’s list', async ({ page }) => {
        const GiB = 1024 ** 3
        await page.route(
            url => url.pathname === '/api/client/v1/servers',
            async route => {
                const response = await route.fetch()
                const body = await readJson(response)
                const data = body.data.map(
                    (server: { name: string; limits: object }) => ({
                        ...server,
                        ...(server.name === LIMITS_SERVER && {
                            limits: {
                                ...server.limits,
                                cpu: 1,
                                memory: 1.5 * GiB,
                                disk: 12 * GiB,
                            },
                        }),
                    })
                )

                await route.fulfill({ response, json: { ...body, data } })
            }
        )
        await page.goto('/')

        await expect(
            page.getByRole('row', { name: new RegExp(LIMITS_SERVER) })
        ).toContainText('1 vCPU · 1.5 GiB · 12 GiB')
    })
})

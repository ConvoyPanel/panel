import { type Page, expect, test } from '@playwright/test'

import { getData, readJson } from './support/api'
import { LIMITS_SERVER, storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

/** Opens the seeded server's admin page with some fields of it changed. */
const openServer = async (page: Page, patch: Record<string, unknown>) => {
    await page.route(
        url => /\/api\/admin\/servers\/\d+$/.test(url.pathname),
        async route => {
            const response = await route.fetch()
            const body = await readJson(response)
            Object.assign(body.data, patch)
            await route.fulfill({ response, json: body })
        }
    )

    const [server] = await getData(
        page,
        `/api/admin/servers?filter[name]=${encodeURIComponent(LIMITS_SERVER)}`
    )
    if (!server) throw new Error(`No ${LIMITS_SERVER}; did the seeder run?`)

    await page.goto(`/admin/servers/${server.id}`)

    return server
}

test('a node that is down is named as the cause', async ({ page }) => {
    const server = await openServer(page, { isNodeUnreachable: true })

    await expect(
        page.getByText("This server's node can't be reached")
    ).toBeVisible()
    await expect(page.getByRole('link', { name: 'Open node' })).toHaveAttribute(
        'href',
        `/admin/nodes/${server.nodeId}`
    )

    const migrate = page.getByRole('button', { name: 'Migrate' })
    await expect(migrate).toHaveAttribute('aria-disabled', 'true')
    await migrate.hover()
    await expect(page.getByRole('tooltip')).toContainText("can't be reached")
})

test('a flag is explained above the graphs, with what to do', async ({
    page,
}) => {
    await openServer(page, {
        flaggedAt: new Date().toISOString(),
        flagReason: 'missing_bridge',
        flagProperties: { node: 'pve-2', bridge: 'vmbr1' },
    })

    const notice = page
        .getByRole('status')
        .filter({ hasText: 'which has no vmbr1' })
    await expect(notice).toBeVisible()
    await expect(
        notice.getByRole('link', { name: 'Open network' })
    ).toBeVisible()

    const specifications = page.getByText('Specifications', { exact: true })
    const above = await notice.boundingBox()
    const below = await specifications.boundingBox()
    expect(above!.y).toBeLessThan(below!.y)

    await expect(page.getByRole('button', { name: 'Migrate' })).toHaveAttribute(
        'aria-disabled',
        'true'
    )
})

test('a preset whose image was deleted says so', async ({ page }) => {
    await page.route('**/api/admin/server-presets*', route =>
        route.fulfill({
            json: {
                data: [
                    {
                        uuid: '5f4b1c52-7f0e-4c0b-9d0e-000000000002',
                        name: 'Small web server',
                        description: null,
                        settings: {
                            nodeId: null,
                            limits: {
                                cpu: 2,
                                memory: 2 * 1024 ** 3,
                                disk: 20 * 1024 ** 3,
                            },
                            imageGroupUuid: null,
                            imageUuid: '5f4b1c52-7f0e-4c0b-9d0e-000000000003',
                        },
                        createdAt: '2026-12-20T10:00:00Z',
                        updatedAt: '2026-12-20T10:00:00Z',
                    },
                ],
            },
        })
    )

    await page.goto('/admin/server-presets')
    await expect(
        page.getByRole('row', { name: /Small web server/ })
    ).toContainText('Image deleted')
})

test('an import without a node leads to adding one', async ({ page }) => {
    await page.route(
        url => url.pathname === '/api/admin/nodes',
        route =>
            route.fulfill({
                json: {
                    data: [],
                    pagination: {
                        total: 0,
                        count: 0,
                        perPage: 100,
                        currentPage: 1,
                        totalPages: 1,
                    },
                },
            })
    )

    await page.goto('/admin/servers/import')
    await expect(page.getByText('No nodes', { exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Add node' })).toHaveAttribute(
        'href',
        '/admin/nodes/create'
    )
})

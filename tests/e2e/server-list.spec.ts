import { expect, test } from '@playwright/test'

import { LIMITS_SERVER, storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

// The list was read once: a new server said Installing until the page was
// reloaded, long after it was up.
test('a server that is installing turns Ready by itself', async ({ page }) => {
    let lifecycle = 'installing'
    await page.route(
        url => url.pathname === '/api/admin/servers',
        async route => {
            const response = await route.fetch()
            const body = await response.json()

            await route.fulfill({
                response,
                json: {
                    ...body,
                    items: body.items.map((server: { name: string }) =>
                        server.name === LIMITS_SERVER
                            ? { ...server, lifecycle }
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
    await expect(row).toContainText('Ready', { timeout: 10_000 })
})

test.describe('as the owner', () => {
    test.use({ storageState: storageState('user') })

    test('a 1.5 GiB server says so in its owner’s list', async ({ page }) => {
        const GiB = 1024 ** 3
        await page.route(
            url => url.pathname === '/api/client/servers',
            async route => {
                const response = await route.fetch()
                const body = await response.json()
                const items = body.items.map((server: { name: string }) => ({
                    ...server,
                    ...(server.name === LIMITS_SERVER && {
                        cpu: 1,
                        memory: 1.5 * GiB,
                        disk: 12 * GiB,
                    }),
                }))

                await route.fulfill({ response, json: { ...body, items } })
            }
        )
        await page.goto('/')

        await expect(
            page.getByRole('row', { name: new RegExp(LIMITS_SERVER) })
        ).toContainText('1 vCPU · 1.5 GiB · 12 GiB')
    })
})

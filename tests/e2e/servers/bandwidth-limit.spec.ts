import { Page, expect, test } from '@playwright/test'

import { signInAsAdmin } from '../support/auth'

test.beforeEach(async ({ page }) => {
    await signInAsAdmin(page)
})

// The seeded server (E2eSeeder) is in install_failed and has no bandwidth
// limit, so answer with a finished install and the limit under test. The server
// is read by its short id and, from the Overview, by its full UUID.
const serveBandwidth = async (
    page: Page,
    limit: number | null,
    usage: number
) => {
    await page.route(
        /\/api\/client\/servers\/e2e00000(-[0-9a-f-]+)?$/,
        async route => {
            const response = await route.fetch()
            const json = await response.json()
            json.data.status = null
            json.data.limits.bandwidth = limit
            json.data.usages.bandwidth = usage
            await route.fulfill({ response, json })
        }
    )
}

const hardwareRow = (page: Page, label: string) =>
    page.locator('dl').filter({ has: page.getByText(label, { exact: true }) })

const bandwidthCard = (page: Page) =>
    page
        .locator('div')
        .filter({
            has: page.getByRole('heading', {
                name: 'Bandwidth Usage',
                exact: true,
            }),
        })
        .last()

// #267: a limit of 0 read as no limit, while the panel throttled the server.
test('shows a bandwidth limit of 0 as 0, not unlimited', async ({ page }) => {
    await serveBandwidth(page, 0, 0)

    await page.goto('/servers/e2e00000/settings/hardware')
    await expect(hardwareRow(page, 'Bandwidth Limit')).toHaveText(
        'Bandwidth Limit0 Bytes'
    )

    await page.goto('/servers/e2e00000')
    const card = bandwidthCard(page)
    await expect(card).toContainText('0 / 0 B')
    await expect(card).not.toContainText('Unlimited')
    await expect(card.getByRole('heading', { level: 4 })).toHaveText('100')
})

test('shows the usage of a server over a limit of 0', async ({ page }) => {
    await serveBandwidth(page, 0, 5 * 1024 ** 3)

    await page.goto('/servers/e2e00000')
    await expect(bandwidthCard(page)).toContainText('5 GiB / 0 B')
})

test('shows a blank bandwidth limit as unlimited', async ({ page }) => {
    await serveBandwidth(page, null, 5 * 1024 ** 3)

    await page.goto('/servers/e2e00000/settings/hardware')
    await expect(hardwareRow(page, 'Bandwidth Limit')).toHaveText(
        'Bandwidth LimitUnlimited'
    )

    await page.goto('/servers/e2e00000')
    const card = bandwidthCard(page)
    await expect(card).toContainText('5 GiB / Unlimited')
    await expect(card.getByRole('heading', { level: 4 })).toHaveText('0')
})

test('shows the share of a bandwidth limit used', async ({ page }) => {
    await serveBandwidth(page, 10 * 1024 ** 3, 5 * 1024 ** 3)

    await page.goto('/servers/e2e00000')
    const card = bandwidthCard(page)
    await expect(card).toContainText('5 / 10 GiB')
    await expect(card.getByRole('heading', { level: 4 })).toHaveText('50')
})

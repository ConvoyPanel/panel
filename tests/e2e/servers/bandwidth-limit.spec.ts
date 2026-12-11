import { Page, expect, test } from '@playwright/test'

import { signInAsAdmin } from '../support/auth'

test.beforeEach(async ({ page }) => {
    await signInAsAdmin(page)
})

// The Overview keeps polling, so a faked request can still be in flight.
test.afterEach(async ({ page }) => {
    await page.unrouteAll({ behavior: 'ignoreErrors' })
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
    await expect(card.getByText('0 / 0 B', { exact: true })).toBeVisible()
    await expect(card.getByRole('heading', { level: 4 })).toHaveText('100')
})

test('shows the usage of a server over a limit of 0', async ({ page }) => {
    await serveBandwidth(page, 0, 5 * 1024 ** 3)

    await page.goto('/servers/e2e00000')
    await expect(
        bandwidthCard(page).getByText('5 GiB / 0 B', { exact: true })
    ).toBeVisible()
})

test('shows a blank bandwidth limit as unlimited', async ({ page }) => {
    await serveBandwidth(page, null, 5 * 1024 ** 3)

    await page.goto('/servers/e2e00000/settings/hardware')
    await expect(hardwareRow(page, 'Bandwidth Limit')).toHaveText(
        'Bandwidth LimitUnlimited'
    )

    await page.goto('/servers/e2e00000')
    const card = bandwidthCard(page)
    await expect(
        card.getByText('5 GiB / Unlimited', { exact: true })
    ).toBeVisible()
    await expect(card.getByRole('heading', { level: 4 })).toHaveText('0')
})

test('shows the share of a bandwidth limit used', async ({ page }) => {
    await serveBandwidth(page, 10 * 1024 ** 3, 5 * 1024 ** 3)

    await page.goto('/servers/e2e00000')
    const card = bandwidthCard(page)
    await expect(card.getByText('5 / 10 GiB', { exact: true })).toBeVisible()
    await expect(card.getByRole('heading', { level: 4 })).toHaveText('50')
})

// Usage is 0 after the monthly reset.
test('shows no usage against a limit in the limit unit', async ({ page }) => {
    await serveBandwidth(page, 10 * 1024 ** 3, 0)

    await page.goto('/servers/e2e00000')
    const card = bandwidthCard(page)
    await expect(card.getByText('0 / 10 GiB', { exact: true })).toBeVisible()
    await expect(card.getByRole('heading', { level: 4 })).toHaveText('0')
})

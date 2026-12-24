import { Page, expect, test } from '@playwright/test'

import { api, readJson } from './support/api'
import { LIMITS_SERVER, storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

/** The seeded server, with something in the log about it. */
const changedServer = async (page: Page) => {
    const url = `/api/admin/servers?filter[name]=${encodeURIComponent(LIMITS_SERVER)}`
    const [server] = (await readJson(await api(page).get(url))).data

    const response = await api(page).patch(
        `/api/admin/servers/${server.uuid}`,
        { name: LIMITS_SERVER }
    )
    expect(response.ok(), await response.text()).toBe(true)

    return server
}

const entries = (page: Page) => page.getByRole('main').getByRole('listitem')

test('narrows the audit log to one server and to dates', async ({ page }) => {
    const server = await changedServer(page)

    await page.goto('/admin/audit-log')
    await page.getByRole('button', { name: 'Server', exact: true }).click()
    await page.getByPlaceholder('Search servers').fill(LIMITS_SERVER)
    await page.getByRole('option', { name: LIMITS_SERVER }).click()

    await expect(page).toHaveURL(new RegExp(`server=${server.id}`))
    const links = entries(page).getByRole('link', { name: LIMITS_SERVER })
    await expect(links.first()).toHaveAttribute(
        'href',
        `/admin/servers/${server.id}`
    )
    // The whole log stays on screen until the narrower one has loaded.
    await expect(
        entries(page).filter({ hasNot: page.getByRole('link') })
    ).toHaveCount(0)

    await page.getByRole('button', { name: 'Dates' }).click()
    await page.getByLabel('To', { exact: true }).fill('2020-01-31')
    await expect(page.getByText('No matching activity')).toBeVisible()
    await page.getByRole('button', { name: 'Clear dates' }).click()
    await expect(links.first()).toBeVisible()
})

test("shows a server's activity on its admin pages", async ({ page }) => {
    const server = await changedServer(page)

    await page.goto(`/admin/servers/${server.id}`)
    await page
        .getByRole('navigation', { name: 'Main' })
        .getByRole('link', { name: 'Activity' })
        .click()

    await expect(page).toHaveURL(
        new RegExp(`/admin/servers/${server.id}/activity$`)
    )
    await expect(entries(page).first()).toBeVisible()
})

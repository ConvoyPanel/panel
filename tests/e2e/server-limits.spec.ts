import { Page, expect, test } from '@playwright/test'

import { api } from './support/api'
import { LIMITS_SERVER, storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

/** Opens Build & limits for the seeded server, whose limits all start off. */
const openLimits = async (page: Page) => {
    const url = `/api/admin/servers?filter[name]=${encodeURIComponent(LIMITS_SERVER)}`
    const response = await api(page).get(url)

    if (!response.ok()) {
        throw new Error(`GET ${url} answered ${response.status()}: ${await response.text()}`)
    }

    const { items } = await response.json()
    const [server] = Array.isArray(items) ? items : items.data

    if (!server) throw new Error(`No ${LIMITS_SERVER} server; did the E2eSeeder run?`)

    await page.goto(`/admin/servers/${server.id}/settings`)
}

// Turning a limit on empties its field. Saved like that, the blank used to
// coerce to 0: no backups, or a bandwidth quota of nothing, which throttles the
// server.
for (const label of ['Backups', 'Backup storage', 'Monthly quota']) {
    test(`asks for a number when ${label} is turned on and left blank`, async ({ page }) => {
        await openLimits(page)

        let sent: unknown
        await page.route('**/settings/build', async route => {
            sent = route.request().postDataJSON()
            await route.abort()
        })

        const toggle = page.getByRole('switch', { name: label, exact: true })
        const form = page.locator('form').filter({ has: toggle })
        await toggle.click()
        await form.getByRole('button', { name: 'Save changes' }).click()

        await expect(form.getByText('Required', { exact: true })).toBeVisible()
        expect(sent).toBeUndefined()
    })
}

import { Page, expect, test } from '@playwright/test'

import { api } from './support/api'
import { LIMITS_SERVER, storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

/**
 * Opens Build & limits for the seeded server, whose limits all start off. It
 * has no bridge on record, like a server whose bridge was removed, and saves
 * anyway.
 */
const openLimits = async (page: Page) => {
    const url = `/api/admin/servers?filter[name]=${encodeURIComponent(LIMITS_SERVER)}`
    const response = await api(page).get(url)

    if (!response.ok()) {
        throw new Error(
            `GET ${url} answered ${response.status()}: ${await response.text()}`
        )
    }

    const { items } = await response.json()
    const [server] = Array.isArray(items) ? items : items.data

    if (!server)
        throw new Error(`No ${LIMITS_SERVER} server; did the E2eSeeder run?`)

    await page.goto(`/admin/servers/${server.id}/settings`)
}

// Turning a limit on empties its field. Saved like that, the blank used to
// coerce to 0: no backups, or a bandwidth quota of nothing, which throttles the
// server.
for (const label of ['Backups', 'Backup storage', 'Monthly quota']) {
    test(`asks for a number when ${label} is turned on and left blank`, async ({
        page,
    }) => {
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

// Usage is counted in bytes, so the field held something like 369.3149757385254
// (in MiB then). The form took whole MiB only and refused to save anything, and a save
// wrote the usage it loaded back, dropping what was counted since.
test('saves a change with usage untouched, and leaves usage out', async ({
    page,
}) => {
    await openLimits(page)

    let sent: Record<string, unknown> | undefined
    await page.route('**/settings/build', async route => {
        sent = route.request().postDataJSON()
        await route.abort()
    })

    const usage = page.locator('input[name=bandwidthUsage]')
    const form = page.locator('form').filter({ has: usage })
    const cpu = form.locator('input[name=cpu]')
    await cpu.fill(String(Number(await cpu.inputValue()) + 1))
    await form.getByRole('button', { name: 'Save changes' }).click()

    await expect.poll(() => sent).toBeDefined()
    expect(sent).not.toHaveProperty('bandwidth_usage')
    await expect(usage).toHaveValue('0.361')
})

test('sends usage in bytes when it is edited', async ({ page }) => {
    await openLimits(page)

    let sent: Record<string, unknown> | undefined
    await page.route('**/settings/build', async route => {
        sent = route.request().postDataJSON()
        await route.abort()
    })

    const usage = page.locator('input[name=bandwidthUsage]')
    const form = page.locator('form').filter({ has: usage })
    await usage.fill('12.5')
    await form.getByRole('button', { name: 'Save changes' }).click()

    await expect.poll(() => sent).toBeDefined()
    expect(sent?.bandwidth_usage).toBe(12.5 * 1024 ** 3)
})

// Everything on the page is counted as New server counts it.
test('a size typed in GiB goes as bytes, and the speed says its Mbit/s', async ({
    page,
}) => {
    await openLimits(page)

    let sent: Record<string, unknown> | undefined
    await page.route('**/settings/build', async route => {
        sent = route.request().postDataJSON()
        await route.abort()
    })

    const memory = page.locator('input[name=memory]')
    const form = page.locator('form').filter({ has: memory })
    await memory.fill('1.5')
    await form
        .getByRole('switch', { name: 'Speed limit', exact: true })
        .click()
    await form.locator('input[name=speedLimit]').fill('100')
    await expect(form.getByText('Caps every NIC at 800 Mbit/s.')).toBeVisible()
    await form.getByRole('button', { name: 'Save changes' }).click()

    await expect.poll(() => sent).toBeDefined()
    expect(sent).toEqual({ memory: 1.5 * 1024 ** 3, speed_limit: 100_000_000 })
})

// The API takes limits in bytes, so one needn't be a whole MiB. The form took
// whole MiB only, so a limit like that stopped the page saving anything. Only
// the edit is sent: the rest may have been changed in another tab since. The
// limits are put in the server's response here: saving them through the API
// would reach for a Proxmox node the suite doesn't have.
test('saves an edit beside limits that are not whole MiB, and sends only that', async ({
    page,
}) => {
    const limit = 1_500_000_000

    await page.route(
        url => /\/api\/admin\/servers\/\d+$/.test(url.pathname),
        async route => {
            const response = await route.fetch()
            const body = await response.json()
            body.data.backupSizeLimit = limit
            body.data.bandwidthLimit = limit
            await route.fulfill({ response, json: body })
        }
    )

    let sent: Record<string, unknown> | undefined
    await page.route('**/settings/build', async route => {
        sent = route.request().postDataJSON()
        await route.abort()
    })

    await openLimits(page)

    const cpu = page.locator('input[name=cpu]')
    const form = page.locator('form').filter({ has: cpu })
    await expect(form.locator('input[name=bandwidthLimit]')).toHaveValue(
        '1.397'
    )
    const wanted = Number(await cpu.inputValue()) + 1
    await cpu.fill(String(wanted))
    await form.getByRole('button', { name: 'Save changes' }).click()

    await expect.poll(() => sent).toBeDefined()
    expect(sent).toEqual({ cpu: wanted })
})

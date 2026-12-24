import { Page, expect, test } from '@playwright/test'

import { api, readJson } from './support/api'
import { BUILD_NODE, LIMITS_SERVER, storageState, users } from './support/users'

const open = async (page: Page, path: string) => {
    await page.goto(path)
    await page.getByRole('button', { name: 'Search', exact: true }).click()

    const menu = page.getByRole('dialog', { name: 'Command menu' })
    await expect(menu).toBeVisible()

    return {
        input: menu.getByRole('combobox'),
        options: menu.getByRole('option'),
        option: (name: string | RegExp) => menu.getByRole('option', { name }),
    }
}

test.describe('as staff', () => {
    test.use({ storageState: storageState('superadmin') })

    test('finds every page by its name and by other words for it', async ({
        page,
    }) => {
        const { input, options } = await open(page, '/admin/servers')

        for (const [search, first] of [
            ['telemetry', 'Telemetry'],
            ['single sign-on', 'Single sign-on'],
            ['mail', 'Mail'],
            ['anchor', 'Anchor'],
            ['firewall', 'Policies'],
            ['2fa', 'Accounts'],
            ['dark', 'Use the dark theme'],
            ['log out', 'Sign out'],
        ] as const) {
            await input.fill(search)
            await expect(options.first(), search).toHaveText(first)
        }

        // Letters that only appear in this order don't make a match.
        await input.fill('mlg')
        await expect(options).toHaveCount(0)
    })

    test('finds a server by its VMID and a user by email', async ({ page }) => {
        const response = await api(page).get(
            `/api/admin/servers?filter[name]=${encodeURIComponent(LIMITS_SERVER)}`
        )
        const [server] = (await readJson(response)).data
        const { input, option } = await open(page, '/admin')

        await input.fill(String(server.vmid))
        await option(
            new RegExp(`${LIMITS_SERVER}.*VMID ${server.vmid}`)
        ).click()
        await expect(page).toHaveURL(new RegExp(`/admin/servers/${server.id}$`))

        const again = await open(page, '/admin')
        await again.input.fill(users.guest)
        await again.option(new RegExp(users.guest)).click()
        await expect(page).toHaveURL(/\/admin\/users\/\d+$/)
    })

    test('finds a node by its name', async ({ page }) => {
        const { input, option } = await open(page, '/admin')

        await input.fill(BUILD_NODE)
        await option(new RegExp(`^${BUILD_NODE}`)).click()
        await expect(page).toHaveURL(/\/admin\/nodes\/\d+/)
        await expect(
            page.getByRole('heading', { name: BUILD_NODE })
        ).toBeVisible()
    })
})

test.describe('as a customer', () => {
    test.use({ storageState: storageState('user') })

    test('offers the pages a customer has', async ({ page }) => {
        const { input, options, option } = await open(page, '/')

        await expect(input).toHaveAttribute(
            'placeholder',
            'Search pages and servers'
        )
        await expect(option(/admin|New server/i)).toHaveCount(0)

        await input.fill('password')
        await expect(options.first()).toHaveText('Security')
        await options.first().click()
        await expect(page).toHaveURL(/\/account\/security$/)
    })
})

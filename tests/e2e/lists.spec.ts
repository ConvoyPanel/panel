import { Page, expect, test } from '@playwright/test'

import { api, readJson } from './support/api'
import { storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

const searchBox = (page: Page) => page.getByRole('searchbox').first()

// Every value here means something else as JSON, which is how the router reads the URL by default.
for (const [name, path] of [
    ['servers', '/admin/servers'],
    ['users', '/admin/users'],
    ['nodes', '/admin/nodes'],
]) {
    test(`searches the ${name} list for text that reads as a number`, async ({
        page,
    }) => {
        await page.goto(path!)
        const heading = page.locator('h1').first()
        const title = await heading.innerText()

        for (const text of ['109', '1e3', 'true', 'null']) {
            await searchBox(page).fill('')
            await searchBox(page).pressSequentially(text, { delay: 40 })
            await expect(page).toHaveURL(new RegExp(`query=${text}`))

            await page.reload()
            await expect(heading).toHaveText(title)
            await expect(searchBox(page)).toHaveValue(text)
        }
    })
}

test('drops a page number that is none', async ({ page }) => {
    await page.goto('/admin/servers?page=abc&perPage=')

    await expect(searchBox(page)).toBeVisible()
})

test('drops a sort the list does not have', async ({ page }) => {
    for (const path of [
        '/admin/servers?sort=bogus',
        '/admin/users?sort=-NAME',
        '/admin/isos?sort=bogus',
    ]) {
        await page.goto(path)

        await expect(page).not.toHaveURL(/sort=/)
        await expect(page.getByText("Couldn't load")).toHaveCount(0)
    }
})

test('finds a node in the command menu', async ({ page }) => {
    const nodes = await readJson(await api(page).get('/api/admin/nodes'))
    const name: string = nodes.data[0].displayName

    await page.goto('/admin')
    await expect(page.locator('h1').first()).toBeVisible()
    await page.keyboard.press('ControlOrMeta+k')
    await page.getByRole('combobox').fill(name)

    await expect(
        page.getByRole('option', { name: new RegExp(name) }).first()
    ).toBeVisible()
})

test('shows the secret of the first webhook', async ({ page }) => {
    const client = api(page)
    const { data } = await readJson(await client.get('/api/admin/webhooks'))
    for (const { uuid } of data) {
        await client.delete(`/api/admin/webhooks/${uuid}`)
    }

    await page.goto('/admin/webhooks')
    await page.getByRole('button', { name: 'Add webhook' }).click()

    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('URL').fill('https://example.com/hook')
    await dialog.getByRole('checkbox', { name: 'All events' }).click()
    await dialog.getByRole('button', { name: 'Add webhook' }).click()

    await expect(dialog.getByText('Copy it now.')).toBeVisible()
})

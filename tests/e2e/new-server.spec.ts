import { Page, expect, test } from '@playwright/test'

import { api, findUser } from './support/api'
import { UPLOAD_IMAGE, storageState, users } from './support/users'

test.use({ storageState: storageState('superadmin') })

const owner = (page: Page) =>
    page.getByRole('button', { name: 'Owner', exact: true })

/** Holds every search of the Owner list back, as a slow connection would. */
const slowSearch = async (page: Page, delay: number) => {
    await page.route(
        url =>
            url.pathname === '/api/admin/users' &&
            !!url.searchParams.get('filter[*]'),
        async route => {
            await new Promise(resolve => setTimeout(resolve, delay))
            await route.continue()
        }
    )
}

test.describe('Owner', () => {
    // The rows of the previous search stayed pickable until the new ones were
    // in, so typing a name and pressing Enter gave the server to someone else.
    test('Enter pressed before the results are in waits for them', async ({
        page,
    }) => {
        await slowSearch(page, 600)
        await page.goto('/admin/servers/create')
        await owner(page).click()

        const list = page.getByRole('listbox')
        await expect(list.getByRole('option').first()).toBeVisible()
        await page.getByPlaceholder('Search users').fill(users.user)
        await page.keyboard.press('Enter')

        await expect(list.getByRole('option', { selected: true })).toHaveCount(
            0
        )
        await expect(owner(page)).toContainText('E2E User')
        await expect(list).toBeHidden()
    })

    test('several matches are shown, with the first one highlighted', async ({
        page,
    }) => {
        await slowSearch(page, 600)
        await page.goto('/admin/servers/create')
        await owner(page).click()
        await page.getByPlaceholder('Search users').fill('@e2e.test')
        await page.keyboard.press('Enter')

        const first = page
            .getByRole('listbox')
            .getByRole('option', { selected: true })
        await expect(first).toContainText('@e2e.test')
        await expect(owner(page)).toContainText('Select a user')

        const name = await first.innerText()
        await page.keyboard.press('Enter')
        await expect(owner(page)).toContainText(name.split('\n')[1]!)
    })

    test('a customer who has no account yet can be added on the way', async ({
        page,
    }) => {
        const email = `new-${Date.now()}@e2e.test`

        await page.goto('/admin/servers/create')
        await page.getByLabel('Server name').fill('web-1')
        await owner(page).click()
        await page.getByPlaceholder('Search users').fill(email)
        await page.getByRole('option', { name: `Create user ${email}` }).click()

        const dialog = page.getByRole('dialog', { name: 'Add user' })
        await expect(dialog.getByLabel('Email')).toHaveValue(email)
        await dialog.getByLabel('Name').fill('Ada Byron')
        await dialog.getByLabel('Password').fill(`long-enough-${email}`)
        await dialog.getByRole('button', { name: 'Add user' }).click()

        await expect(dialog).toBeHidden()
        await expect(owner(page)).toContainText('Ada Byron')
        await expect(page.getByLabel('Server name')).toHaveValue('web-1')

        const { id } = await findUser(page, email)
        expect((await api(page).delete(`/api/admin/users/${id}`)).ok()).toBe(
            true
        )
    })
})

test('Enter in the image search takes the only match', async ({ page }) => {
    // The seeded image has no build, so it can't be picked. Give it one.
    await page.route(
        url => /\/image-groups\/[^/]+\/images$/.test(url.pathname),
        async route => {
            const response = await route.fetch()
            const { data } = await response.json()

            await route.fulfill({
                response,
                json: {
                    data: data.map((image: object) => ({
                        ...image,
                        latestVersion: {
                            uuid: crypto.randomUUID(),
                            version: '1.0.0',
                            disks: [],
                            size: 0,
                            minimumDisk: 0,
                            source: 'manual',
                            isActive: true,
                            builtAt: null,
                        },
                    })),
                },
            })
        }
    )

    await page.goto('/admin/servers')
    await page.getByRole('button', { name: 'New server' }).click()

    const image = page.getByRole('button', { name: 'Image', exact: true })
    await image.click()

    const search = page.getByRole('searchbox', { name: 'Search images' })
    await search.fill(UPLOAD_IMAGE)
    await expect(page.getByRole('option', { name: UPLOAD_IMAGE })).toBeVisible()
    await search.press('Enter')

    await expect(search).toBeHidden()
    await expect(image).toContainText(UPLOAD_IMAGE)
})

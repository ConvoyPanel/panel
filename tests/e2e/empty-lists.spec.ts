import { Page, expect, test } from '@playwright/test'

import { storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

const LIST = /\/api\/admin\/webhooks\?/

/** Answers the Webhooks list with no records, once `answer` is called. */
const holdEmptyList = async (page: Page) => {
    let answer = () => {}
    const held = new Promise<void>(resolve => (answer = resolve))
    await page.unroute(LIST)
    await page.route(LIST, async route => {
        await held
        await route.fulfill({
            json: {
                items: [],
                pagination: {
                    total: 0,
                    count: 0,
                    perPage: 20,
                    currentPage: 1,
                    totalPages: 0,
                },
            },
        })
    })

    return answer
}

const title = (page: Page) =>
    page.getByRole('heading', { level: 1, name: 'Webhooks' })

test('an empty list keeps its title and has nothing to search', async ({
    page,
}) => {
    const answer = await holdEmptyList(page)
    await page.goto('/admin/webhooks')
    await expect(title(page)).toBeVisible()
    await expect(page.getByPlaceholder('Search webhooks')).toBeVisible()
    const before = await title(page).boundingBox()

    answer()
    await expect(
        page.getByRole('heading', { level: 2, name: 'No webhooks' })
    ).toBeVisible()
    await expect(page.getByPlaceholder('Search webhooks')).toBeHidden()
    expect(await title(page).boundingBox()).toEqual(before)
})

test('a list that was empty last time loads without a search or gray rows', async ({
    page,
}) => {
    const answerFirst = await holdEmptyList(page)
    answerFirst()
    await page.goto('/admin/webhooks')
    await expect(page.getByText('No webhooks')).toBeVisible()

    const answer = await holdEmptyList(page)
    await page.reload()
    await expect(title(page)).toBeVisible()
    await expect(page.getByPlaceholder('Search webhooks')).toBeHidden()
    await expect(page.getByRole('table')).toBeHidden()
    await expect(page.locator('main [data-slot=skeleton]')).toHaveCount(0)

    answer()
    await expect(page.getByText('No webhooks')).toBeVisible()
})

test('gray rows match the ones that came last time', async ({ page }) => {
    const list = /\/api\/admin\/users\?/
    const rows = page.getByRole('table').getByRole('row')
    const columns = () =>
        page
            .getByRole('columnheader')
            .evaluateAll(labels =>
                labels.map(label =>
                    Math.round(label.getBoundingClientRect().width)
                )
            )

    await page.goto('/admin/users')
    await expect(page.getByText('user@e2e.test')).toBeVisible()
    const count = await rows.count()
    const widths = await columns()

    let answer = () => {}
    const held = new Promise<void>(resolve => (answer = resolve))
    await page.route(list, async route => {
        await held
        await route.fallback()
    })
    await page.reload()
    await expect(
        page.locator('main [data-slot=skeleton]').first()
    ).toBeVisible()
    expect(await rows.count()).toBe(count)
    expect(await columns()).toEqual(widths)

    answer()
    await expect(page.getByText('user@e2e.test')).toBeVisible()
})

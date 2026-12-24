import { expect, test } from '@playwright/test'

import { storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

test('a search shows that it is looking until the rows answer it', async ({
    page,
}) => {
    await page.goto('/admin/users')
    await expect(page.getByRole('row').nth(1)).toBeVisible()

    let answer = () => {}
    const held = new Promise<void>(resolve => (answer = resolve))
    await page.route(/\/api\/admin\/users\?.*guest/, async route => {
        await held
        await route.fallback()
    })

    const search = page.getByPlaceholder('Search users')
    const spinner = page
        .getByRole('group')
        .filter({ has: search })
        .locator('svg.animate-spin')
    await expect(spinner).toBeHidden()

    const asked = page.waitForRequest(/\/api\/admin\/users\?.*guest/)
    await search.fill('guest')
    await expect(spinner).toBeVisible()
    await asked

    answer()
    await expect(spinner).toBeHidden()
    await expect(page.getByRole('row')).toHaveCount(2)
})

test('a list that fails says so within seconds', async ({ page }) => {
    await page.route(/\/api\/admin\/users\?/, route =>
        route.fulfill({ status: 500, json: { message: 'Server Error' } })
    )
    await page.goto('/admin/users')

    // Three tries more took seven seconds.
    await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible({
        timeout: 4000,
    })
})

test('the IPAM figures show a dash when they can not be loaded', async ({
    page,
}) => {
    await page.route(/\/api\/admin\/address-block-groups/, route =>
        route.fulfill({ status: 500, json: { message: 'Server Error' } })
    )
    await page.goto('/admin/ipam')

    await expect(page.getByText('—', { exact: true })).toHaveCount(3)
})

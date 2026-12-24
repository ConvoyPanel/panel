import { Page, expect, test } from '@playwright/test'

import { storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

const openForm = async (page: Page) => {
    await page.goto('/admin/users')
    await page.getByRole('button', { name: 'Add user' }).click()

    const dialog = page.getByRole('dialog', { name: 'Add user' })

    return {
        dialog,
        password: dialog.getByRole('textbox', { name: 'Password' }),
        generate: dialog.getByRole('button', { name: 'Generate' }),
        options: dialog.getByRole('button', { name: 'Password options' }),
    }
}

test('Generate makes the kind that was used last', async ({ page }) => {
    const { password, generate, options } = await openForm(page)

    await generate.click()
    const random = await password.inputValue()
    expect(random).toMatch(/[a-z]/)
    expect(random).toMatch(/[A-Z]/)
    expect(random).toMatch(/\d/)
    expect(random).toMatch(/[^a-zA-Z\d]/)
    // Shown, so that it can be read.
    await expect(password).toHaveAttribute('type', 'text')

    await generate.click()
    await expect(password).not.toHaveValue(random)

    await options.click()
    await page.getByRole('button', { name: 'Passphrase' }).click()
    await expect(password).toHaveValue(/^([A-Z][a-z]+\d?-){4}[A-Z][a-z]+\d?$/)

    // The same words with another separator, not others.
    const words = (await password.inputValue()).split('-')
    await page.getByRole('button', { name: '_', exact: true }).click()
    await expect(password).toHaveValue(words.join('_'))

    const again = await openForm(page)
    await again.generate.click()
    await expect(again.password).toHaveValue(
        /^([A-Z][a-z]+\d?_){4}[A-Z][a-z]+\d?$/
    )
})

test('a server’s password keeps what the panel asks for', async ({ page }) => {
    await page.goto('/admin/servers/create')
    await page.evaluate(() =>
        localStorage.setItem(
            'convoy:password-recipe',
            JSON.stringify({ kind: 'random', symbols: false })
        )
    )
    await page.goto('/admin/servers')
    await page.getByRole('button', { name: 'New server' }).click()

    const dialog = page.getByRole('dialog', { name: 'New server' })
    await dialog.getByRole('button', { name: 'Password options' }).click()
    await expect(page.getByRole('switch', { name: /Symbols/ })).toBeDisabled()
    await expect(dialog.getByRole('textbox', { name: 'Password' })).toHaveValue(
        /[^a-zA-Z\d]/
    )
})

for (const [width, height] of [
    [320, 480],
    [390, 664],
    [1024, 520],
] as const) {
    test(`the menu stays on a ${width} by ${height} screen`, async ({
        page,
    }) => {
        await page.setViewportSize({ width, height })
        const { options } = await openForm(page)
        await options.click()

        const menu = page
            .getByRole('dialog')
            .filter({ has: page.getByRole('slider') })
            .last()
        await page.getByRole('button', { name: 'Passphrase' }).click()
        const box = (await page
            .locator('[data-slot=popover-content]')
            .boundingBox())!
        expect(box.x).toBeGreaterThanOrEqual(0)
        expect(box.y).toBeGreaterThanOrEqual(0)
        expect(box.x + box.width).toBeLessThanOrEqual(width)
        expect(box.y + box.height).toBeLessThanOrEqual(height)

        // The last setting can be reached.
        const number = page.getByRole('switch', { name: 'Number' })
        await number.click()
        await expect(number).not.toBeChecked()
        await expect(menu).toBeVisible()
    })
}

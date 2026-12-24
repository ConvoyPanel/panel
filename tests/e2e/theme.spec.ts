import { Page, expect, test } from '@playwright/test'

import { storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

const DARK = 'rgb(27, 28, 32)'

const background = (page: Page) =>
    page.evaluate(
        () => getComputedStyle(document.documentElement).backgroundColor
    )

const chooseTheme = (page: Page, theme: string) =>
    page.addInitScript(value => localStorage.setItem('theme', value), theme)

test('a dark panel is dark before its scripts and styles are in', async ({
    page,
}) => {
    await chooseTheme(page, 'dark')
    await page.route(/\.(js|css|tsx?)(\?|$)|:3000\//, route => route.abort())
    await page.goto('/admin', { waitUntil: 'commit' })

    await expect.poll(() => background(page)).toBe(DARK)
    expect(
        await page.evaluate(
            () => getComputedStyle(document.documentElement).colorScheme
        )
    ).toBe('dark')
})

test('System follows the system while the panel is open', async ({ page }) => {
    await chooseTheme(page, 'system')
    await page.emulateMedia({ colorScheme: 'light' })
    await page.goto('/admin/users')
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
    expect(await background(page)).toBe('rgb(255, 255, 255)')

    await page.emulateMedia({ colorScheme: 'dark' })
    await expect.poll(() => background(page)).toBe(DARK)

    await page.emulateMedia({ colorScheme: 'light' })
    await expect.poll(() => background(page)).toBe('rgb(255, 255, 255)')
})

test('a chosen theme stays when the system changes', async ({ page }) => {
    await chooseTheme(page, 'light')
    await page.emulateMedia({ colorScheme: 'dark' })
    await page.goto('/admin/users')
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

    expect(await background(page)).toBe('rgb(255, 255, 255)')
})

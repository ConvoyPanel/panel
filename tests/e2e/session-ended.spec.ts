import { type Page, expect, test } from '@playwright/test'

import { signIn, submitSignIn } from './support/auth'
import { users } from './support/users'

/** What a revoked session looks like to the page: every request answers 401. */
const endSession = async (page: Page) => {
    // Any answer still on its way would bring the cookies back.
    await page.waitForLoadState('networkidle')
    await page.context().clearCookies()
}

test('a page whose sign-in has ended goes to the sign-in page and back', async ({
    page,
}) => {
    await signIn(page, 'superadmin')
    await page.goto('/admin/users')
    await expect(page.getByRole('table').getByText(users.user)).toBeVisible()

    await endSession(page)
    await page.getByRole('link', { name: 'Images', exact: true }).click()

    await expect(page).toHaveURL(/\/auth\/login/)
    await expect(page.getByText("You've been signed out.")).toBeVisible()

    await submitSignIn(page, 'superadmin')
    await expect(page).toHaveURL(/\/admin\/images/)
})

test('text in a form is kept while signing in again', async ({ page }) => {
    await signIn(page, 'superadmin')
    await page.goto('/admin/users')
    await page.getByRole('button', { name: 'Add user' }).click()

    const form = page.getByRole('dialog', { name: 'Add user' })
    await form.getByLabel('Name').fill('Ada Lovelace')
    await form.getByLabel('Email').fill('ada-kept@e2e.test')

    await endSession(page)
    await form.getByRole('button', { name: 'Add user' }).click()

    const ended = page.getByRole('alertdialog', {
        name: "You've been signed out",
    })
    await expect(ended).toBeVisible()

    const [tab] = await Promise.all([
        page.waitForEvent('popup'),
        ended.getByRole('link', { name: 'Sign in' }).click(),
    ])
    await submitSignIn(tab, 'superadmin')
    await tab.close()
    await page.evaluate(() => window.dispatchEvent(new Event('focus')))

    await expect(ended).toBeHidden()
    await expect(form.getByLabel('Name')).toHaveValue('Ada Lovelace')
})

test('signing out yourself shows no notice', async ({ page }) => {
    await signIn(page, 'user')
    await page.getByRole('button', { name: 'Open account menu' }).click()
    await page.getByRole('menuitem', { name: 'Sign out' }).click()

    await expect(page).toHaveURL(/\/auth\/login$/)
    await expect(page.getByText("You've been signed out.")).toHaveCount(0)
})

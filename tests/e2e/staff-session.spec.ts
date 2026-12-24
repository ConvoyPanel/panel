import { type Page, expect, test } from '@playwright/test'

import { findUser } from './support/api'
import { signIn } from './support/auth'
import { users } from './support/users'

const signInAsAndBack = async (page: Page) => {
    await signIn(page, 'superadmin')
    const customer = await findUser(page, users.user)
    await page.goto(`/admin/users/${customer.id}`)

    await page.getByRole('button', { name: 'Sign in as' }).click()
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Sign in' })
        .click()

    const bar = page.getByRole('region', { name: 'Signed in as another user' })
    await expect(bar).toContainText(`Signed in as ${customer.name}`)

    // Above every page, also one that scrolls.
    await page.goto('/account')
    await page.mouse.wheel(0, 600)
    await expect(bar).toBeInViewport()

    await bar.getByRole('button', { name: 'Back to your account' }).click()

    await expect(page).toHaveURL(new RegExp(`/admin/users/${customer.id}$`))
    await expect(bar).toHaveCount(0)
    await expect(
        page.getByRole('heading', { name: customer.name })
    ).toBeVisible()
}

test('staff sign in as a customer and go back', async ({ page }) => {
    await signInAsAndBack(page)
})

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 780 } })

    // The confirmation has a history entry of its own there, and taking it
    // away must not stop the sign-in.
    test('staff sign in as a customer and go back', async ({ page }) => {
        await signInAsAndBack(page)
    })
})

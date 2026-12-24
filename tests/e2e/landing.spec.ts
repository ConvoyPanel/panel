import { expect, test } from '@playwright/test'

import { signIn } from './support/auth'
import { storageState } from './support/users'

test.describe('signing in', () => {
    test('takes an admin without servers to the admin console', async ({
        page,
    }) => {
        await signIn(page, 'superadmin')
        await expect(page).toHaveURL(/\/admin$/)
    })

    test('takes everyone else to their servers', async ({ page }) => {
        await signIn(page, 'user')
        await expect(page).toHaveURL(url => url.pathname === '/')
    })

    test('says why the panel can’t answer', async ({ page }) => {
        const message = 'The panel is out for this test.'
        await page.route('**/api/auth/login', route =>
            route.fulfill({
                status: 503,
                json: { message, code: 'database_unreachable' },
            })
        )

        await page.goto('/auth/login')
        await page.getByLabel('Email').fill('admin@e2e.test')
        await page.getByLabel('Password').fill('wrong')
        await page.getByRole('button', { name: 'Sign in', exact: true }).click()

        await expect(page.getByText(message)).toBeVisible()
    })
})

test.describe('the settings', () => {
    test.use({ storageState: storageState('superadmin') })

    test('open on Accounts', async ({ page }) => {
        await page.goto('/admin/settings')
        await expect(page).toHaveURL(/\/admin\/settings\/account$/)
    })

    test('pick the mail port with the encryption', async ({ page }) => {
        const pick = async (option: RegExp) => {
            await page.getByRole('combobox', { name: 'Encryption' }).click()
            await page.getByRole('option', { name: option }).click()
        }

        await page.goto('/admin/settings/mail')
        const port = page.getByLabel('Port')
        await pick(/STARTTLS/)
        await port.fill('587')

        await pick(/Implicit TLS/)
        await expect(port).toHaveValue('465')
        await pick(/None/)
        await expect(port).toHaveValue('25')

        // A port the admin typed stays.
        await port.fill('2525')
        await pick(/STARTTLS/)
        await expect(port).toHaveValue('2525')
    })
})

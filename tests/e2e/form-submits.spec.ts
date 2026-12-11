import { expect, test } from '@playwright/test'

import { PASSWORD, storageState, users } from './support/users'

test.use({ storageState: storageState('superadmin') })

test('confirming identity to change the email does not save the profile', async ({
    page,
}) => {
    const profileSaves: string[] = []
    page.on('request', request => {
        if (
            request.method() === 'PATCH' &&
            new URL(request.url()).pathname === '/api/client/account/profile'
        ) {
            profileSaves.push(request.url())
        }
    })

    // Unconfirmed until the gate confirms, so the gate opens over the email dialog.
    let confirmed = false
    page.on('request', request => {
        if (new URL(request.url()).pathname === '/api/auth/identity/confirm') {
            confirmed = true
        }
    })
    await page.route('**/api/auth/identity', route =>
        confirmed
            ? route.continue()
            : route.fulfill({ json: { confirmed: false, expires_in: null } })
    )
    // Refused, so the account keeps its address for the specs after this one.
    const taken = 'The email has already been taken.'
    await page.route('**/api/client/account/email', route =>
        route.fulfill({
            status: 422,
            json: { message: taken, errors: { email: [taken] } },
        })
    )

    await page.goto('/account')
    await page.getByRole('button', { name: 'Change', exact: true }).click()

    const gate = page.getByRole('dialog', { name: 'Authorization required' })
    await gate.getByRole('textbox', { name: 'Password' }).fill(PASSWORD)
    await gate.getByRole('button', { name: 'Confirm' }).click()
    await expect(gate).toBeHidden()

    const dialog = page.getByRole('dialog', { name: 'Change email' })
    await dialog.getByLabel('Email').fill('someone-else@e2e.test')
    await dialog.getByRole('button', { name: 'Change email' }).click()
    await expect(dialog.getByText(taken)).toBeVisible()
    // A bubbled submit saves the profile alongside the email; give it time to go out.
    await page.waitForTimeout(500)

    expect(profileSaves).toEqual([])
    await expect(page.getByText('Profile updated')).toHaveCount(0)
    await expect(page.getByText("Couldn't change the email")).toHaveCount(0)
})

test('a refused user shows the field error without a toast', async ({
    page,
}) => {
    await page.goto('/admin/users')
    await page.getByRole('button', { name: 'Add user' }).click()

    const dialog = page.getByRole('dialog', { name: 'Add user' })
    await dialog.getByLabel('Name').fill('E2E Duplicate')
    await dialog.getByLabel('Email').fill(users.user)
    await dialog.getByRole('button', { name: 'Add user' }).click()

    await expect(dialog.getByLabel('Email')).toHaveAttribute(
        'aria-invalid',
        'true'
    )
    await expect(page.getByText("Couldn't save the user")).toHaveCount(0)
})

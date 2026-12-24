import { expect, test } from '@playwright/test'

import { api } from './support/api'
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

    // The identity check is answered here, never by the server: a real confirmation stays on the
    // superadmin's session, which later spec files share, and their gates would then not open.
    // Unconfirmed until the gate confirms, so the gate opens over the email dialog.
    let confirmed = false
    const status = () => ({
        confirmed,
        expires_in: confirmed ? 900 : null,
        has_passkey: false,
    })
    await page.route('**/api/auth/identity', route =>
        route.fulfill({ json: status() })
    )
    await page.route('**/api/auth/identity/confirm', route => {
        confirmed = true

        return route.fulfill({ json: status() })
    })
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

    const gate = page.getByRole('dialog', { name: "Confirm it's you" })
    // An account without a passkey is only asked for its password, by name.
    await expect(gate.getByRole('tab')).toHaveCount(0)
    await gate
        .getByRole('textbox', {
            name: `Convoy password for ${users.superadmin}`,
        })
        .fill(PASSWORD)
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

test('adding a block to a pool updates its count', async ({ page }) => {
    // Any pool an earlier, failed run left behind. Deleting a pool deletes its blocks.
    await page.goto('/admin/ipam')
    const name = 'E2E Pool counts'
    const search = await api(page).get(
        `/api/admin/address-block-groups?filter[*]=${encodeURIComponent(name)}`
    )
    expect(search.ok()).toBe(true)
    const { items } = await search.json()
    const pools: { id: number; name: string }[] = Array.isArray(items)
        ? items
        : items.data
    for (const leftover of pools.filter(pool => pool.name === name)) {
        await api(page).delete(`/api/admin/address-block-groups/${leftover.id}`)
    }

    const created = await api(page).post('/api/admin/address-block-groups', {
        name,
    })
    expect(created.ok()).toBe(true)
    const pool = (await created.json()).data as { id: number }

    try {
        await page.goto(`/admin/ipam/${pool.id}`)

        const blocks = page.getByRole('tab', { name: /^Blocks/ })
        await expect(blocks).toHaveText('Blocks0')

        await page.getByRole('button', { name: 'Add block' }).click()
        const dialog = page.getByRole('dialog', { name: 'Add block' })
        await dialog.getByLabel('Base IP').fill('198.51.100.0')
        await dialog.getByLabel('Gateway').fill('198.51.100.1')
        await dialog.getByRole('button', { name: 'Add block' }).click()
        await expect(dialog).toBeHidden()

        await expect(blocks).toHaveText('Blocks1')
    } finally {
        await api(page).delete(`/api/admin/address-block-groups/${pool.id}`)
    }
})

test('a refused setting shows the field error without a toast', async ({
    page,
}) => {
    const uncaught: string[] = []
    page.on('pageerror', error => uncaught.push(error.message))

    await page.goto('/admin/settings/anchor')

    // The browser takes any scheme, the panel only http and https.
    const field = page.getByLabel('Panel URL')
    await field.fill('ftp://panel.e2e.test')
    await page.getByRole('button', { name: 'Save changes' }).click()

    await expect(field).toHaveAttribute('aria-invalid', 'true')
    await expect(page.getByText("Couldn't update Anchor settings")).toHaveCount(
        0
    )
    expect(uncaught).toEqual([])
})

import { expect, test } from '@playwright/test'

import { api } from './support/api'
import { PASSWORD, UPLOAD_GROUP, storageState, users } from './support/users'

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
    // This panel has no mail server, so the address is typed twice.
    const email = dialog.getByLabel('New email', { exact: true })
    const again = dialog.getByLabel('Repeat the new email')
    await email.fill('someone-else@e2e.test')
    await again.fill('someone-elze@e2e.test')
    await dialog.getByRole('button', { name: 'Change email' }).click()
    await expect(dialog.getByText("The addresses don't match")).toBeVisible()
    await again.fill('someone-else@e2e.test')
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
        await dialog
            .getByLabel('Network', { exact: true })
            .fill('198.51.100.0/24')
        await expect(
            dialog.getByText('256 addresses, 254 usable')
        ).toBeVisible()
        await dialog.getByLabel('Gateway').fill('198.51.100.1')
        await expect(
            dialog.getByText('256 addresses, 253 usable')
        ).toBeVisible()
        await dialog.getByRole('button', { name: 'Add block' }).click()
        await expect(dialog).toBeHidden()

        await expect(blocks).toHaveText('Blocks1')
    } finally {
        await api(page).delete(`/api/admin/address-block-groups/${pool.id}`)
    }
})

test('a dialog opened before an empty list has loaded stays open', async ({
    page,
}) => {
    let answer = () => {}
    const asked = new Promise<void>(resolve => (answer = resolve))
    await page.route(
        url => url.pathname === '/api/admin/address-block-groups',
        async route => {
            await asked
            await route.fulfill({
                json: {
                    items: [],
                    pagination: {
                        total: 0,
                        count: 0,
                        perPage: 20,
                        currentPage: 1,
                        totalPages: 1,
                    },
                },
            })
        }
    )

    await page.goto('/admin/ipam')
    await page.getByRole('button', { name: 'Add pool' }).click()
    const dialog = page.getByRole('dialog', { name: 'Add pool' })
    await dialog.getByLabel('Name').fill('Frankfurt')
    answer()

    await expect(page.getByText('No pools')).toBeAttached()
    await expect(dialog.getByLabel('Name')).toHaveValue('Frankfurt')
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

test('empty and overlong fields say so in the panel’s words', async ({
    page,
}) => {
    // The start of an ISO 9660 disc: its volume descriptor is in the 17th sector.
    const disc = Buffer.alloc(40_000)
    disc.write('CD001', 32_769)

    await page.goto('/admin/isos')
    await page.getByRole('button', { name: 'Add ISO' }).click()

    const dialog = page.getByRole('dialog', { name: 'Add ISO' })
    await dialog.getByLabel('Name', { exact: true }).fill('a'.repeat(41))
    await dialog.getByRole('button', { name: 'Add ISO' }).click()
    await expect(
        dialog.getByText('Must be at most 40 characters')
    ).toBeVisible()
    await expect(dialog.getByText('Required')).toBeVisible()

    // The upload fills the file name in, so its error goes.
    await dialog.locator('input[type=file]').setInputFiles({
        name: 'debian-12.iso',
        mimeType: 'application/octet-stream',
        buffer: disc,
    })
    await expect(dialog.getByLabel('File name')).toHaveValue('debian-12.iso')
    await expect(dialog.getByText('Required')).toHaveCount(0)
})

test('mail is turned off by clearing the host, whatever the port', async ({
    page,
}) => {
    const settings = {
        host: 'smtp.e2e.test',
        port: 587,
        username: '',
        encryption: 'tls',
        fromAddress: 'panel@e2e.test',
        fromName: 'Convoy',
        passwordSet: false,
        deliverable: true,
    }
    const bodies: unknown[] = []
    await page.route('**/api/admin/settings/mail', route => {
        const isSave = route.request().method() === 'PUT'
        if (isSave) bodies.push(route.request().postDataJSON())

        return route.fulfill({
            json: { data: isSave ? { ...settings, host: '' } : settings },
        })
    })
    await page.goto('/admin/settings/mail')

    // Nothing has changed yet.
    const save = page.getByRole('button', { name: 'Save changes' })
    await expect(page.getByLabel('Host')).toHaveValue('smtp.e2e.test')
    await expect(save).toBeDisabled()

    await page.getByLabel('Host').fill('')
    await page.getByLabel('Port').fill('')
    await save.click()

    await expect(page.getByText('Mail settings updated')).toBeVisible()
    expect(bodies).toEqual([expect.objectContaining({ host: '', port: null })])
})

test('an open image group is in the address, and Back closes it', async ({
    page,
}) => {
    await page.goto('/admin/images')
    await page.getByRole('button', { name: UPLOAD_GROUP, exact: true }).click()

    const sheet = page.getByRole('dialog', { name: UPLOAD_GROUP })
    await expect(sheet).toBeVisible()
    await expect(page).toHaveURL(/[?&]group=[0-9a-f-]{36}/)

    await page.reload()
    await expect(sheet).toBeVisible()

    await page.goBack()
    await expect(sheet).toBeHidden()
    await expect(page).toHaveURL(/\/admin\/images$/)
})

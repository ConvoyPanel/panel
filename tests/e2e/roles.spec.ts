import { Page, expect, test } from '@playwright/test'

import { api, assignRole, readJson } from './support/api'
import { PASSWORD, ROLE_PREFIX, storageState, users } from './support/users'

test.describe.configure({ mode: 'serial' })

/**
 * What the limited role grants, each with the label of its checkbox in the role
 * dialog, and the admin nav items that should follow from it.
 */
const PERMISSIONS: Record<string, string> = {
    'overview.read': 'Dashboard and updates',
    'image-groups.read': 'View images',
    'users.read': 'View accounts',
    'users.manage': 'Manage accounts and roles',
}
const VISIBLE = ['Dashboard', 'Images', 'Users', 'Roles']
const HIDDEN = [
    'Nodes',
    'Servers',
    'ISOs',
    'API tokens',
    'Audit log',
    'Settings',
]

const ROLE_NAME = `${ROLE_PREFIX}Image support ${Date.now()}`

const adminNav = (page: Page) => page.getByRole('navigation', { name: 'Main' })

test.describe('as the superadmin', () => {
    test.use({ storageState: storageState('superadmin') })

    test('creates a limited role and assigns it to the plain user', async ({
        page,
    }) => {
        await page.goto('/admin/roles')
        await page.getByRole('button', { name: 'Add role' }).click()

        const dialog = page.getByRole('dialog', { name: 'Add role' })
        await dialog.getByLabel('Name').fill(ROLE_NAME)
        for (const label of Object.values(PERMISSIONS)) {
            await dialog
                .getByRole('checkbox', { name: label, exact: true })
                .check()
        }

        const created = page.waitForResponse(
            r =>
                r.request().method() === 'POST' &&
                r.url().endsWith('/api/admin/admin-roles')
        )
        await dialog.getByRole('button', { name: 'Add role' }).click()

        const response = await created
        expect(response.status()).toBe(201)
        const body = await readJson(response)
        const role = body.data ?? body
        expect([...role.permissions].sort()).toEqual(
            Object.keys(PERMISSIONS).sort()
        )
        await expect(page.getByText('Role created')).toBeVisible()

        // Through the user form, which asks for the admin's identity and then
        // for a second look before it sends anything.
        await page.goto('/admin/users')
        await page
            .getByRole('row', { name: new RegExp(users.user) })
            .getByRole('button', { name: /^Actions for/ })
            .click()
        await page.getByRole('menuitem', { name: 'Edit' }).click()

        const form = page.getByRole('dialog', { name: /^Edit / })
        await form.getByRole('combobox', { name: 'Admin role' }).click()
        await page.getByRole('option', { name: ROLE_NAME }).click()

        let sent = false
        page.on('request', request => {
            if (
                request.method() === 'PUT' &&
                request.url().includes('/api/admin/users/')
            )
                sent = true
        })
        await form.getByRole('button', { name: 'Save' }).click()

        const identity = page.getByRole('dialog', {
            name: "Confirm it's you",
        })
        await identity.getByRole('textbox', { name: 'Password' }).fill(PASSWORD)
        await identity.getByRole('button', { name: 'Confirm' }).click()
        await expect(identity).toBeHidden()

        const confirm = page.getByRole('dialog', {
            name: new RegExp(`^Assign ${ROLE_NAME} to `),
        })
        await expect(confirm).toContainText(
            `${ROLE_NAME} includes: Dashboard and updates`
        )
        expect(sent).toBe(false)

        const assigned = page.waitForResponse(
            r =>
                r.request().method() === 'PUT' &&
                r.url().includes('/api/admin/users/')
        )
        await confirm.getByRole('button', { name: 'Assign role' }).click()
        expect((await assigned).ok()).toBe(true)
        await expect(page.getByText('User updated')).toBeVisible()
        await expect(form).toBeHidden()
    })

    test('asks before adding a permission to a role someone holds', async ({
        page,
    }) => {
        await page.goto('/admin/roles')
        await page
            .getByRole('row', { name: new RegExp(ROLE_NAME) })
            .getByRole('button', { name: /^Actions for/ })
            .click()
        await page.getByRole('menuitem', { name: 'Edit' }).click()

        const form = page.getByRole('dialog', { name: `Edit ${ROLE_NAME}` })
        await form
            .getByRole('checkbox', { name: 'View ISOs', exact: true })
            .check()

        let sent = false
        page.on('request', request => {
            if (
                request.method() === 'PUT' &&
                request.url().includes('/api/admin/admin-roles/')
            )
                sent = true
        })
        await form.getByRole('button', { name: 'Save' }).click()

        // Identity was confirmed by the previous test, inside its window.
        const confirm = page.getByRole('dialog', {
            name: `Add permissions to ${ROLE_NAME}?`,
        })
        await expect(confirm).toContainText(
            '1 account holds this role and will get: View ISOs.'
        )
        await confirm.getByRole('button', { name: 'Cancel' }).click()
        await expect(confirm).toBeHidden()
        await expect(form).toBeVisible()
        expect(sent).toBe(false)
    })

    test('keeps the dialog scrolled where it was when a permission is ticked', async ({
        page,
    }) => {
        await page.goto('/admin/roles')
        await page.getByRole('button', { name: 'Add role' }).click()

        const popup = page.getByRole('dialog', { name: 'Add role' })
        // The dialog's scroll container.
        const body = popup.locator('[data-slot=responsive-dialog-body]')
        // The label, not the checkbox: a label click focuses the control it
        // points at, which is what used to scroll the dialog.
        const label = popup.locator(
            'label[for="permission-image-groups.manage"]'
        )
        // Scroll events are dispatched on the next frame.
        const nextFrame = () =>
            page.evaluate(
                () => new Promise(resolve => requestAnimationFrame(resolve))
            )

        await label.scrollIntoViewIfNeeded()
        expect(await body.evaluate(el => el.scrollTop)).toBeGreaterThan(0)
        await nextFrame()

        // Chromium jumps to the top and then back to the focused checkbox, so
        // the final scrollTop can land within a few pixels of where it started.
        // Record every scroll instead.
        const scrolls = await body.evaluateHandle(el => {
            const seen: number[] = []
            el.addEventListener('scroll', () => seen.push(el.scrollTop))

            return seen
        })

        await label.click()

        await expect(
            popup.getByRole('checkbox', { name: 'Manage images', exact: true })
        ).toBeChecked()
        await nextFrame()
        expect(await scrolls.jsonValue()).toEqual([])
    })
})

test.describe('as the plain user holding the limited role', () => {
    test.use({ storageState: storageState('user') })

    test('sees only the admin areas the role grants', async ({ page }) => {
        await page.goto('/admin')
        await expect(page).toHaveURL(/\/admin/)

        const nav = adminNav(page)
        for (const item of VISIBLE) {
            await expect(
                nav.getByRole('link', { name: item, exact: true })
            ).toBeVisible()
        }
        for (const item of HIDDEN) {
            await expect(
                nav.getByRole('link', { name: item, exact: true })
            ).toHaveCount(0)
        }
    })

    test('can read what the role grants and gets 403 everywhere else', async ({
        page,
    }) => {
        await page.goto('/admin')
        const client = api(page)

        expect((await client.get('/api/admin/image-groups')).status()).toBe(200)
        expect((await client.get('/api/admin/users')).status()).toBe(200)

        for (const url of [
            '/api/admin/nodes',
            '/api/admin/isos',
            '/api/admin/servers',
            '/api/admin/settings/permissions',
        ]) {
            expect((await client.get(url)).status(), url).toBe(403)
        }

        // image-groups.read, not .manage
        expect(
            (
                await client.post('/api/admin/image-groups', { name: 'Nope' })
            ).status()
        ).toBe(403)
    })

    test('cannot author roles', async ({ page }) => {
        await page.goto('/admin/roles')
        await expect(page.getByText(ROLE_NAME)).toBeVisible()
        await expect(
            page.getByRole('button', { name: 'Add role' })
        ).toHaveCount(0)

        const response = await api(page).post('/api/admin/admin-roles', {
            name: `${ROLE_PREFIX}Self-made`,
            description: null,
            permissions: ['settings.manage'],
        })
        expect(response.status()).toBe(403)
        expect((await readJson(response)).message).toBe(
            'Only a full administrator can author roles.'
        )
    })
})

test.describe('as the plain user once the role is taken away', () => {
    test.use({ storageState: storageState('user') })

    test('is kept out of the admin area', async ({ page, browser }) => {
        const admin = await browser.newContext({
            storageState: storageState('superadmin'),
        })
        const adminPage = await admin.newPage()
        await adminPage.goto('/admin')

        const revoked = await assignRole(adminPage, users.user, null)
        expect(revoked.ok(), await revoked.text()).toBe(true)
        await admin.close()

        await page.goto('/admin')
        await expect(page).not.toHaveURL(/\/admin/)
        expect((await api(page).get('/api/admin/image-groups')).status()).toBe(
            403
        )
    })
})

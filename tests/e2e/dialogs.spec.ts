import { Page, expect, test } from '@playwright/test'

import { api, readJson } from './support/api'
import {
    LIMITS_SERVER,
    PASSWORD,
    ROLE_PREFIX,
    storageState,
} from './support/users'

test.use({ storageState: storageState('superadmin') })

const createRole = async (page: Page, name: string) => {
    await page.goto('/admin/roles')
    const created = await api(page).post('/api/admin/admin-roles', {
        name,
        permissions: ['servers.read'],
    })
    expect(created.ok(), await created.text()).toBe(true)
    await page.reload()
}

const actionsOf = (page: Page, name: string) =>
    page.getByRole('button', { name: `Actions for ${name}` })

test('a confirmation stays open with the reason when its action fails', async ({
    page,
}) => {
    const name = `${ROLE_PREFIX}Refused once`
    const reason = 'Someone was given this role a moment ago.'
    await createRole(page, name)

    let refusals = 0
    await page.route('**/api/admin/admin-roles/*', async route => {
        if (route.request().method() !== 'DELETE' || refusals > 0) {
            return route.continue()
        }

        refusals++
        await route.fulfill({
            status: 409,
            json: { message: reason, code: 'role_in_use' },
        })
    })

    await actionsOf(page, name).click()
    await page.getByRole('menuitem', { name: 'Delete' }).click()

    const dialog = page.getByRole('alertdialog')
    const confirm = dialog.getByRole('button', { name: /Delete/ })
    await confirm.click()
    await expect(dialog.getByText(reason)).toBeVisible()

    // The same press again goes through.
    await confirm.click()
    await expect(dialog).toBeHidden()
    await expect(actionsOf(page, name)).toHaveCount(0)
})

test('a failed save says why inside the dialog', async ({ page }) => {
    const reason = 'Roles are being changed by someone else.'
    await page.route('**/api/admin/admin-roles', route =>
        route.request().method() === 'POST'
            ? route.fulfill({
                  status: 409,
                  json: { message: reason, code: 'conflict' },
              })
            : route.continue()
    )

    await page.goto('/admin/roles')
    await page.getByRole('button', { name: 'Add role' }).click()

    const dialog = page.getByRole('dialog', { name: 'Add role' })
    await dialog.getByLabel('Name').fill(`${ROLE_PREFIX}Never saved`)
    await dialog.getByRole('checkbox').first().click()
    await dialog.getByRole('button', { name: 'Add role' }).click()

    await expect(dialog.getByRole('alert')).toContainText(reason)
    await expect(dialog.getByLabel('Name')).toHaveValue(
        `${ROLE_PREFIX}Never saved`
    )
})

test('a button keeps its width and the focus while it works', async ({
    page,
}) => {
    await page.goto('/admin/users')
    await page.getByRole('button', { name: 'Add user' }).click()

    const dialog = page.getByRole('dialog', { name: 'Add user' })
    await dialog.getByLabel('Name').fill('E2E Slow')
    await dialog.getByLabel('Email').fill('not-an-address@e2e.test')

    let answer = () => {}
    const held = new Promise<void>(resolve => (answer = resolve))
    await page.route('**/api/admin/users', async route => {
        if (route.request().method() !== 'POST') return route.continue()

        await held
        await route.fulfill({
            status: 422,
            json: { message: 'Taken', errors: { email: ['Taken'] } },
        })
    })

    const save = dialog.getByRole('button', { name: 'Add user' })
    const before = await save.boundingBox()
    await save.focus()
    await page.keyboard.press('Enter')

    await expect(save).toHaveAttribute('aria-busy', 'true')
    await expect(save).toBeFocused()
    expect((await save.boundingBox())?.width).toBe(before?.width)

    answer()
    await expect(dialog.getByText('Taken')).toBeVisible()
})

test('focus goes back to what opened a dialog', async ({ page }) => {
    const name = `${ROLE_PREFIX}Focus`
    await createRole(page, name)

    // The menu that opened it is gone by then, so its button gets the focus.
    await actionsOf(page, name).click()
    await page.getByRole('menuitem', { name: 'Edit' }).click()
    await expect(
        page.getByRole('dialog', { name: `Edit ${name}` })
    ).toBeVisible()
    await page.keyboard.press('Escape')

    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(actionsOf(page, name)).toBeFocused()
})

test('the identity check asks for the password alone without a passkey', async ({
    page,
}) => {
    await page.route('**/api/auth/identity', route =>
        route.fulfill({
            json: { confirmed: false, expires_in: null, has_passkey: false },
        })
    )

    await page.goto('/account')
    await page.getByRole('button', { name: 'Change', exact: true }).click()

    const gate = page.getByRole('dialog', { name: "Confirm it's you" })
    const password = gate.getByRole('textbox', { name: /^Convoy password/ })
    await expect(password).toBeFocused()
    await expect(password).toHaveAttribute('autocomplete', 'current-password')
    await expect(gate.getByRole('tab')).toHaveCount(0)
    await password.fill(PASSWORD)
})

test('Enter in the search opens the first match', async ({ page }) => {
    await page.goto('/admin/roles')
    await expect(page.getByRole('heading', { name: 'Roles' })).toBeVisible()
    await page.keyboard.press('ControlOrMeta+k')

    const search = page.getByRole('dialog').getByRole('combobox')
    await search.fill('E2E Limits')
    const match = page.getByRole('option', { name: /E2E Limits/ }).first()
    await expect(match).toHaveAttribute('aria-selected', 'true')

    await page.keyboard.press('Enter')
    await expect(page).toHaveURL(/\/admin\/servers\/\d+/)
})

test('the tab is named after the page and the record', async ({ page }) => {
    await page.goto('/admin/roles')
    await expect(page).toHaveTitle('Roles | Convoy')

    await page.goto('/admin/no-such-page')
    await expect(page).toHaveTitle('Page not found | Convoy')
})

test('a graph says its lowest and highest value', async ({ page }) => {
    await page.goto('/admin/servers')
    const found = await api(page).get(
        `/api/admin/servers?filter[name]=${encodeURIComponent(LIMITS_SERVER)}`
    )
    const [{ uuid }] = (await readJson(found)).data
    const now = Date.now()
    await page.route(
        url => url.pathname === `/api/client/v1/servers/${uuid}/statistics`,
        route =>
            route.fulfill({
                json: {
                    data: Array.from({ length: 60 }, (_, i) => ({
                        cpuUsed: i / 100,
                        memoryUsed: 1024 ** 3,
                        network: { in: 1000 * i, out: 500 * i },
                        disk: { read: 1000, write: 1000 },
                        timestamp: new Date(
                            now - (59 - i) * 60_000
                        ).toISOString(),
                    })),
                },
            })
    )

    await page.goto(`/servers/${uuid}/graphs`)
    await expect(
        page.getByText(/^CPU from .+: lowest 0(\.0)?%, highest 59(\.0)?%$/)
    ).toBeAttached()
})

test.describe('a form with something typed in it', () => {
    const open = async (page: Page) => {
        await page.getByRole('button', { name: 'Add user' }).click()
        const form = page.getByRole('dialog', {
            name: 'Add user',
            includeHidden: true,
        })
        await expect(form).toBeVisible()

        return form
    }
    const question = (page: Page) =>
        page.getByRole('dialog', { name: 'Discard your changes?' })

    test.beforeEach(({ page }) => page.goto('/admin/users'))

    test('asks before a click outside or Escape closes it', async ({
        page,
    }) => {
        const form = await open(page)
        const name = form.getByLabel('Name')
        await name.fill('Marta Nowak')

        await page.mouse.click(20, 400)
        await expect(question(page)).toBeVisible()
        const keep = question(page).getByRole('button', {
            name: 'Keep editing',
        })
        await expect(keep).toBeFocused()
        await keep.click()
        await expect(question(page)).toBeHidden()
        await expect(name).toHaveValue('Marta Nowak')
        await expect(name).toBeFocused()

        // Escape in the question answers it with no.
        await page.keyboard.press('Escape')
        await expect(question(page)).toBeVisible()
        await expect(keep).toBeFocused()
        await page.keyboard.press('Escape')
        await expect(question(page)).toBeHidden()
        await expect(form).toBeVisible()

        await page.keyboard.press('Escape')
        await question(page)
            .getByRole('button', { name: 'Discard', exact: true })
            .click()
        await expect(form).toHaveCount(0)

        await open(page)
        await expect(name).toHaveValue('')
    })

    test('closes at once with Cancel, and opens clean', async ({ page }) => {
        const form = await open(page)
        await form.getByLabel('Name').fill('Marta Nowak')
        await form.getByRole('button', { name: 'Cancel' }).click()
        await expect(form).toHaveCount(0)
        await expect(question(page)).toHaveCount(0)

        await open(page)
        await expect(form.getByLabel('Name')).toHaveValue('')
        await page.keyboard.press('Escape')
        await expect(form).toHaveCount(0)
    })

    test('is hidden where the question lies on it', async ({ page }) => {
        const form = await open(page)
        await form.getByLabel('Name').fill('Marta Nowak')
        const save = form.getByRole('button', {
            name: 'Add user',
            includeHidden: true,
        })
        await page.keyboard.press('Escape')
        await expect(question(page)).toBeVisible()

        // Up to the question's top edge, a layer lies over the form's own
        // buttons, or both pairs would show.
        const clearedTop = async () => {
            const { y, height } = (await form.boundingBox())!
            const cleared = await form.evaluate(popup => {
                const layer = getComputedStyle(popup, '::before')

                return layer.opacity === '1'
                    ? parseFloat(layer.getPropertyValue('--cleared'))
                    : 0
            })

            // The form is drawn at 95% behind the question.
            return y + height - cleared * 0.95
        }
        await expect
            .poll(async () => {
                const { y } = (await question(page).boundingBox())!

                return Math.abs((await clearedTop()) - y)
            })
            .toBeLessThan(4)
        expect((await save.boundingBox())!.y).toBeGreaterThan(
            await clearedTop()
        )
    })
})

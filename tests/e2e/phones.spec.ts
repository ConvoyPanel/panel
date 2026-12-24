import { Page, devices, expect, test } from '@playwright/test'

import { api, findUser } from './support/api'
import {
    LIMITS_SERVER,
    ROLE_PREFIX,
    storageState,
    users,
} from './support/users'

// The engine stays the project's own; the rest is a phone.
const { defaultBrowserType: _, ...phone } = devices['iPhone 13']

test.use({ ...phone, storageState: storageState('superadmin') })

const limitsServer = async (page: Page): Promise<{ id: number }> => {
    const response = await api(page).get(
        `/api/admin/servers?filter[name]=${encodeURIComponent(LIMITS_SERVER)}`
    )
    const { items } = await response.json()

    return (Array.isArray(items) ? items : items.data)[0]
}

test('Back closes a sheet and stays on the page', async ({ page }) => {
    await page.goto('/admin/roles')
    await page.goto('/admin/users')
    await page.getByRole('button', { name: 'Add user' }).tap()
    const sheet = page.getByRole('dialog', { name: 'Add user' })
    await expect(sheet).toBeVisible()

    await page.goBack()
    await expect(sheet).toBeHidden()
    await expect(page).toHaveURL(/\/admin\/users/)

    // Closed by hand, a sheet leaves no extra step behind.
    await page.getByRole('button', { name: 'Add user' }).tap()
    await expect(sheet).toBeVisible()
    await sheet.getByRole('button', { name: 'Cancel' }).tap()
    await expect(sheet).toBeHidden()
    await expect
        .poll(() => page.evaluate(() => history.state?.__overlayDepth ?? 0))
        .toBe(0)
    await page.goBack()
    await expect(page).toHaveURL(/\/admin\/roles/)
})

test('a tap anywhere on a row opens the record', async ({ page }) => {
    await page.goto('/admin/servers')
    const row = page.getByRole('listitem').filter({ hasText: LIMITS_SERVER })
    await row.scrollIntoViewIfNeeded()
    const box = (await row.boundingBox())!

    // Beside the name, clear of the checkbox and the ⋯ button.
    await page.touchscreen.tap(box.x + box.width * 0.7, box.y + box.height / 2)
    await expect(page).toHaveURL(/\/admin\/servers\/\d+/)
})

test('a table that folds keeps the ⋯ button on the screen', async ({
    page,
}) => {
    await page.goto('/admin/roles')
    const name = `${ROLE_PREFIX}On a phone with a long name`
    const created = await api(page).post('/api/admin/admin-roles', {
        name,
        permissions: ['servers.read', 'nodes.read', 'users.read'],
    })
    expect(created.ok(), await created.text()).toBe(true)
    await page.reload()

    const actions = page.getByRole('button', { name: `Actions for ${name}` })
    await expect(actions).toBeVisible()
    const { x, width } = (await actions.boundingBox())!
    expect(x + width).toBeLessThanOrEqual(page.viewportSize()!.width)
    await actions.tap()
    await expect(page.getByRole('menuitem', { name: 'Edit' })).toBeVisible()
})

test('Delete and Suspend are in a menu on a user’s page', async ({ page }) => {
    await page.goto('/admin/users')
    const user = await findUser(page, users.user)
    await page.goto(`/admin/users/${user.id}`)

    await expect(page.getByRole('button', { name: 'Delete' })).toHaveCount(0)
    await page.getByRole('button', { name: 'More actions' }).tap()
    await expect(page.getByRole('menuitem', { name: 'Delete' })).toBeVisible()
    await expect(page.getByRole('menuitem', { name: 'Suspend' })).toBeVisible()
})

test('a tap shows a tooltip', async ({ page }) => {
    await page.goto('/admin/audit-log')
    await page.locator('time').first().tap()

    await expect(page.getByRole('tooltip')).toContainText(/\d{4}/)
})

test('a form in a sheet has room on a phone on its side', async ({ page }) => {
    await page.setViewportSize({ width: 734, height: 343 })
    await page.goto('/admin/users')
    await page.getByRole('button', { name: 'Add user' }).tap()

    const sheet = page.getByRole('dialog', { name: 'Add user' })
    const cancel = sheet.getByRole('button', { name: 'Cancel' })
    const submit = sheet.getByRole('button', { name: 'Add user' })
    await expect(submit).toBeInViewport({ ratio: 1 })
    const [left, right] = [
        (await cancel.boundingBox())!,
        (await submit.boundingBox())!,
    ]
    expect(left.y).toBe(right.y)
    expect(left.x + left.width).toBeLessThan(right.x)

    const body = sheet.locator('[data-slot=responsive-dialog-body]')
    expect((await body.boundingBox())!.height).toBeGreaterThan(160)
})

test('the top bar says which server a page is about', async ({ page }) => {
    await page.goto('/admin/servers')
    const { id } = await limitsServer(page)
    await page.goto(`/admin/servers/${id}/settings`)

    const bar = page.getByRole('banner')
    const name = bar.getByRole('link', { name: new RegExp(LIMITS_SERVER) })
    await expect(name).toBeVisible()
    await page.mouse.wheel(0, 2000)
    await expect(name).toBeInViewport({ ratio: 1 })

    await name.tap()
    await expect(page).toHaveURL(new RegExp(`/admin/servers/${id}$`))
    // The page has the name in large type, so the bar leads back to the list.
    await expect(name).toHaveCount(0)
    await bar.getByRole('link', { name: 'Servers' }).tap()
    await expect(page).toHaveURL(/\/admin\/servers$/)
})

test('the search fills the screen, and Cancel closes it', async ({ page }) => {
    await page.goto('/admin/servers')
    await page.getByRole('button', { name: 'Search', exact: true }).tap()

    const menu = page.getByRole('dialog', { name: 'Command menu' })
    await expect(menu).toBeVisible()
    await expect
        .poll(() => menu.boundingBox())
        .toEqual({ x: 0, y: 0, ...page.viewportSize()! })
    await menu.getByRole('combobox').fill(LIMITS_SERVER)
    await expect(
        menu.getByRole('option', { name: new RegExp(LIMITS_SERVER) })
    ).toBeVisible()

    await menu.getByRole('button', { name: 'Cancel' }).tap()
    await expect(menu).toBeHidden()
})

test('a server’s page has its owner, its node and Suspend at once', async ({
    page,
}) => {
    await page.goto('/admin/servers')
    const { id } = await limitsServer(page)
    await page.goto(`/admin/servers/${id}`)

    const main = page.getByRole('main')
    for (const name of ['Restart', 'Shut down', 'Suspend']) {
        await expect(
            main.getByRole('button', { name, exact: true })
        ).toBeInViewport({ ratio: 1 })
    }
    await expect(
        main.getByRole('link', { name: 'E2E User' }).first()
    ).toBeInViewport({ ratio: 1 })

    await main.getByRole('button', { name: 'More actions' }).tap()
    await expect(page.getByRole('menuitem', { name: 'Migrate' })).toBeVisible()
    await expect(page.getByRole('menuitem', { name: 'Suspend' })).toHaveCount(0)
})

test.describe('in German', () => {
    test.use({ locale: 'de-DE', viewport: { width: 320, height: 640 } })

    test('a form’s title isn’t cut by its buttons', async ({ page }) => {
        await page.goto('/admin/server-presets/create')
        const title = page.locator('main h1')
        await expect(title).toBeVisible()
        await expect(page.locator('html')).toHaveAttribute('lang', 'de')

        expect(
            await title.evaluate(
                element => element.scrollWidth <= element.clientWidth
            )
        ).toBe(true)
        expect((await title.boundingBox())!.width).toBeGreaterThan(80)
    })
})

test('nothing runs off a small phone’s screen', async ({ page }) => {
    test.setTimeout(120_000)
    await page.setViewportSize({ width: 320, height: 640 })
    await page.goto('/admin/users')
    const user = await findUser(page, users.user)
    const server = await limitsServer(page)

    for (const path of [
        '/',
        '/account',
        '/admin',
        '/admin/servers',
        `/admin/servers/${server.id}`,
        `/admin/servers/${server.id}/settings`,
        '/admin/nodes',
        '/admin/ipam',
        '/admin/users',
        `/admin/users/${user.id}`,
        '/admin/roles',
        '/admin/relays',
        '/admin/audit-log',
        '/admin/settings/mail',
    ]) {
        await page.goto(path)
        await expect(page.locator('h1').first()).toBeAttached()
        await page.waitForLoadState('networkidle')

        // The panel clips what runs past its edge, so the page's own width
        // says nothing. What a horizontal scroller holds is meant to.
        const cut = await page.evaluate(() =>
            Array.from(
                document.querySelectorAll<HTMLElement>('main button, main a')
            )
                .filter(element => {
                    const { right, width } = element.getBoundingClientRect()
                    if (width === 0 || right <= window.innerWidth) return false

                    for (
                        let box = element.parentElement;
                        box;
                        box = box.parentElement
                    ) {
                        const { overflowX } = getComputedStyle(box)
                        if (overflowX === 'auto' || overflowX === 'scroll') {
                            return false
                        }
                    }

                    return true
                })
                .map(element => element.textContent || element.ariaLabel)
        )
        expect(cut, `${path} cuts off`).toEqual([])
    }
})

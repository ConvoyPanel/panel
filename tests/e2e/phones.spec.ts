import { Locator, Page, devices, expect, test } from '@playwright/test'

import { api, findUser, readJson } from './support/api'
import {
    LIMITS_SERVER,
    ROLE_PREFIX,
    storageState,
    users,
} from './support/users'

// The engine stays the project's own; the rest is a phone.
const { defaultBrowserType: _, ...phone } = devices['iPhone 13']

test.use({ ...phone, storageState: storageState('superadmin') })

const limitsServer = async (
    page: Page
): Promise<{ id: number; uuid: string }> => {
    const response = await api(page).get(
        `/api/admin/servers?filter[name]=${encodeURIComponent(LIMITS_SERVER)}`
    )

    return (await readJson(response)).data[0]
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

test('a sheet without buttons at the bottom has one in its corner', async ({
    page,
}) => {
    await page.goto('/admin/users')
    const { uuid } = await limitsServer(page)
    await page.goto(`/servers/${uuid}`)
    await page.getByRole('button', { name: 'Console', exact: true }).tap()
    const sheet = page.getByRole('dialog', { name: 'Open console' })
    await sheet.getByRole('button', { name: 'Close' }).tap()
    await expect(sheet).toBeHidden()

    await page.goto('/admin/users')
    await page.getByRole('button', { name: 'Add user' }).tap()
    const form = page.getByRole('dialog', { name: 'Add user' })
    await expect(form.getByRole('button', { name: 'Cancel' })).toBeVisible()
    await expect(form.getByRole('button', { name: 'Close' })).toBeHidden()
})

test('Back asks before it closes a form with something typed in it', async ({
    page,
}) => {
    await page.goto('/admin/roles')
    await page.goto('/admin/users')
    await page.getByRole('button', { name: 'Add user' }).tap()
    const sheet = page.getByRole('dialog', {
        name: 'Add user',
        includeHidden: true,
    })
    const question = page.getByRole('dialog', {
        name: 'Discard your changes?',
    })
    await sheet.getByLabel('Name').fill('Marta Nowak')

    // Once to be asked, and once to keep the form.
    await page.goBack()
    await expect(question).toBeVisible()
    await page.goBack()
    await expect(question).toBeHidden()
    await expect(sheet.getByLabel('Name')).toHaveValue('Marta Nowak')
    await expect(page).toHaveURL(/\/admin\/users/)

    await page.goBack()
    await question.getByRole('button', { name: 'Discard', exact: true }).tap()
    await expect(sheet).toHaveCount(0)
    await expect(page).toHaveURL(/\/admin\/users/)
    await expect
        .poll(() => page.evaluate(() => history.state?.__overlayDepth ?? 0))
        .toBe(0)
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

test('a name with a port is whole under a server’s name', async ({ page }) => {
    const address = 'us-west.nodes.e2e.example:20106'
    await page.route(/\/api\/admin\/servers\/\d+$/, async route => {
        const response = await route.fetch()
        const body = await response.json()
        await route.fulfill({
            response,
            json: { ...body, data: { ...body.data, address } },
        })
    })
    await page.goto('/admin/servers')
    const { id } = await limitsServer(page)
    await page.goto(`/admin/servers/${id}`)

    await expect(
        page.getByRole('button', { name: `Copy ${address}` })
    ).toHaveText(address)
    await page.unrouteAll({ behavior: 'ignoreErrors' })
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

test.describe('what a finger hits', () => {
    const heightOf = async (target: Locator) =>
        Math.round((await target.boundingBox())!.height)

    test('is 44px in menus, pickers, the sidebar and under a sheet', async ({
        page,
    }) => {
        await page.goto('/admin/users')

        await page.getByRole('button', { name: 'Actions for E2E User' }).tap()
        const edit = page.getByRole('menuitem', { name: 'Edit' })
        await expect(edit).toBeVisible()
        await expect.poll(() => heightOf(edit)).toBe(44)
        await page.keyboard.press('Escape')

        await page.getByRole('button', { name: 'Open menu' }).tap()
        const link = page
            .getByRole('navigation', { name: 'Main' })
            .getByRole('link', { name: 'Users' })
        await expect(link).toBeVisible()
        await expect.poll(() => heightOf(link)).toBe(44)
        await page.keyboard.press('Escape')

        await page.getByRole('button', { name: 'Add user' }).tap()
        const sheet = page.getByRole('dialog', { name: 'Add user' })
        for (const name of ['Cancel', 'Add user']) {
            const button = sheet.getByRole('button', { name })
            await expect(button).toBeVisible()
            await expect.poll(() => heightOf(button)).toBe(44)
        }

        await page.goto('/admin/servers/create')
        await page.getByRole('button', { name: 'Owner' }).tap()
        const owner = page.getByRole('option').first()
        await expect(owner).toBeVisible()
        await expect.poll(() => heightOf(owner)).toBeGreaterThanOrEqual(44)
    })

    test('reaches past a small button, up to its neighbor', async ({
        page,
    }) => {
        await page.goto('/admin/users')
        const actions = page.getByRole('button', {
            name: 'Actions for E2E User',
        })
        await actions.scrollIntoViewIfNeeded()
        const { x, y, width, height } = (await actions.boundingBox())!
        expect(height).toBeLessThan(30)

        // 7px above the button, on nothing that is drawn.
        await page.touchscreen.tap(x + width / 2, y - 7)
        await expect(page.getByRole('menuitem', { name: 'Edit' })).toBeVisible()
        await page.keyboard.press('Escape')
        await expect
            .poll(() => page.evaluate(() => history.state?.__overlayDepth ?? 0))
            .toBe(0)

        // Whatever is drawn answers for itself, to its last pixel.
        for (const path of [
            '/admin/users',
            '/admin/servers',
            '/admin/nodes',
            '/account/security',
        ]) {
            await page.goto(path)
            await page.waitForLoadState('networkidle')
            const taken = await page.evaluate(() => {
                const targets = 'a[href], button, [role=button]'

                return Array.from(
                    document.querySelectorAll<HTMLElement>(
                        `main :is(${targets})`
                    )
                )
                    .filter(element => {
                        const box = element.getBoundingClientRect()
                        if (box.width < 4 || box.bottom > innerHeight) {
                            return false
                        }

                        const middle = {
                            x: box.x + box.width / 2,
                            y: box.y + box.height / 2,
                        }
                        const owner = (x: number, y: number) =>
                            document.elementFromPoint(x, y)?.closest(targets)
                        if (owner(middle.x, middle.y) !== element) return false

                        return [
                            [box.left + 2, middle.y],
                            [box.right - 2, middle.y],
                            [middle.x, box.top + 2],
                            [middle.x, box.bottom - 2],
                        ].some(([x, y]) => {
                            const hit = owner(x, y)

                            return !!hit && hit !== element
                        })
                    })
                    .map(element => element.ariaLabel || element.textContent)
            })
            expect(taken, path).toEqual([])
        }
    })
})

test('nothing is under the bar at the bottom of the screen', async ({
    page,
}) => {
    const session = await page.context().newCDPSession(page)
    await session.send('Emulation.setSafeAreaInsetsOverride', {
        insets: { bottom: 34 },
    })
    await page.goto('/admin/users')
    const edge = page.viewportSize()!.height - 34
    const bottomOf = async (target: Locator) => {
        const box = (await target.boundingBox())!

        return box.y + box.height
    }

    await page.getByRole('button', { name: 'Add user' }).tap()
    const cancel = page
        .getByRole('dialog', { name: 'Add user' })
        .getByRole('button', { name: 'Cancel' })
    await expect(cancel).toBeVisible()
    await expect.poll(() => bottomOf(cancel)).toBeLessThanOrEqual(edge)
})

test('a sheet stays above the on-screen keyboard', async ({ page }) => {
    // A keyboard makes the visual viewport shorter and leaves the window as it
    // is. Nothing in a headless browser opens one.
    await page.addInitScript(() => {
        const viewport = new EventTarget()
        let keyboard = 0
        Object.defineProperties(viewport, {
            height: { get: () => innerHeight - keyboard },
            width: { get: () => innerWidth },
            offsetTop: { value: 0 },
            offsetLeft: { value: 0 },
            pageTop: { get: () => scrollY },
            pageLeft: { get: () => scrollX },
            scale: { value: 1 },
        })
        Object.defineProperty(window, 'visualViewport', { value: viewport })
        Object.assign(window, {
            openKeyboard: (height: number) => {
                keyboard = height
                viewport.dispatchEvent(new Event('resize'))
            },
        })
    })
    await page.goto('/admin/users')
    await page.getByRole('button', { name: 'Add user' }).tap()
    const sheet = page.getByRole('dialog', { name: 'Add user' })
    const submit = sheet.getByRole('button', { name: 'Add user' })
    await expect(submit).toBeVisible()

    const password = sheet.getByLabel('Password', { exact: true })
    await password.tap()
    await expect(password).toBeFocused()
    await page.evaluate(() =>
        (
            window as unknown as { openKeyboard: (height: number) => void }
        ).openKeyboard(300)
    )

    const top = page.viewportSize()!.height - 300
    await expect
        .poll(async () => {
            const box = (await submit.boundingBox())!

            return box.y + box.height
        })
        .toBeLessThanOrEqual(top)
    await expect(password).toBeInViewport({ ratio: 1 })
    const body = sheet.locator('[data-slot=responsive-dialog-body]')
    const [field, room] = await Promise.all([
        password.boundingBox(),
        body.boundingBox(),
    ])
    expect(field!.y).toBeGreaterThanOrEqual(room!.y)
    expect(field!.y + field!.height).toBeLessThanOrEqual(
        room!.y + room!.height + 1
    )
})

test.describe('with a mouse in a narrow window', () => {
    test.use({ hasTouch: false, isMobile: false })

    test('a sheet’s checkboxes can be clicked and its grabber dragged', async ({
        page,
    }) => {
        await page.goto('/admin/roles')
        await page.getByRole('button', { name: 'Add role' }).click()
        const sheet = page.getByRole('dialog', { name: 'Add role' })
        const checkbox = sheet.getByRole('checkbox').first()
        await checkbox.click()
        await expect(checkbox).toBeChecked()

        const top = async () => Math.round((await sheet.boundingBox())!.y)
        const x = page.viewportSize()!.width / 2
        const rest = await top()
        const drag = async (distance: number) => {
            await page.mouse.move(x, rest + 14)
            await page.mouse.down()
            await page.mouse.move(x, rest + 14 + distance, { steps: 8 })
        }

        await drag(30)
        expect(await top()).toBeGreaterThan(rest + 10)
        await page.mouse.up()
        await expect.poll(top).toBe(rest)

        await drag(400)
        await page.mouse.up()
        await expect(
            page.getByRole('dialog', { name: 'Discard your changes?' })
        ).toBeVisible()
    })
})

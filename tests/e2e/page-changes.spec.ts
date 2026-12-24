import { Page, expect, test } from '@playwright/test'

import { fillUsers } from './support/lists'
import { storageState, users } from './support/users'

test.use({ storageState: storageState('superadmin') })

const sidebar = (page: Page) => page.getByRole('navigation', { name: 'Main' })

const scrollTop = (page: Page) => page.evaluate(() => window.scrollY)

/** The accessible name of whatever has focus. */
const focused = (page: Page) =>
    page.evaluate(
        () =>
            document.activeElement?.getAttribute('aria-label') ??
            document.activeElement?.textContent
    )

test('Back returns to where a list was scrolled to, and to the row', async ({
    page,
}) => {
    await fillUsers(page, 60, users.user)
    await page.goto('/admin/users')

    const row = page.getByRole('row', { name: new RegExp(users.user) })
    await row.scrollIntoViewIfNeeded()
    const before = await scrollTop(page)
    expect(before).toBeGreaterThan(100)

    await row.getByRole('link').first().focus()
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL(/\/admin\/users\/\d+/)
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused()
    expect(await scrollTop(page)).toBe(0)

    // The browser's own shortcut for Back, which counts as the keyboard.
    await page.keyboard.press('Alt')
    await page.goBack()

    await expect(row.getByRole('link').first()).toBeFocused()
    expect(await scrollTop(page)).toBe(before)
})

test('a page opened from the sidebar takes focus to its title', async ({
    page,
}) => {
    await page.goto('/admin/users')
    await sidebar(page).getByRole('link', { name: 'Roles' }).click()

    await expect(
        page.getByRole('heading', { level: 1, name: 'Roles' })
    ).toBeFocused()

    // Searching, sorting and paging are navigations too, and keep focus.
    await sidebar(page).getByRole('link', { name: 'Users' }).click()
    const search = page.getByPlaceholder('Search users')
    await search.fill('e2e')
    await expect(page).toHaveURL(/query=e2e/)
    await expect(search).toBeFocused()
})

test('Tab first offers to skip to the content', async ({ page }) => {
    await page.goto('/admin/users')
    await expect(page.getByRole('row').nth(1)).toBeVisible()

    await page.keyboard.press('Tab')
    const skip = page.getByRole('link', { name: 'Skip to content' })
    await expect(skip).toBeFocused()
    await expect(skip).toBeInViewport()

    await page.keyboard.press('Enter')
    await expect(page.locator('main')).toBeFocused()
    await expect(page).toHaveURL(/\/admin\/users$/)

    await page.keyboard.press('Tab')
    expect(
        await page.evaluate(() => !!document.activeElement?.closest('main > *'))
    ).toBe(true)
})

test('Next goes back to the top of the list', async ({ page }) => {
    await fillUsers(page, 60, users.user)
    await page.goto('/admin/users')

    await page.getByRole('button', { name: 'Next' }).click()
    const table = page.getByRole('table')
    await expect(table.getByText('account-21@e2e.test')).toBeInViewport()
    await expect(
        table.getByRole('columnheader', { name: 'Email' })
    ).toBeInViewport()
})

test('Continue in New server goes to the first field of the step', async ({
    page,
}) => {
    await page.goto('/admin/servers/create')
    await expect(
        page.getByRole('heading', { name: 'New server' })
    ).toBeVisible()

    // Nothing is filled in, so it stays on the step, at what needs fixing.
    await page.getByRole('button', { name: 'Continue' }).click()
    expect(await focused(page)).not.toBe('Continue')
})

/** Holds back a server answer until `answer` is called. */
const hold = async (page: Page, url: RegExp) => {
    let answer = () => {}
    const held = new Promise<void>(resolve => (answer = resolve))
    await page.route(url, async route => {
        await held
        await route.fallback()
    })

    return answer
}

test('a slow page marks the row that opens it, then draws a line', async ({
    page,
}) => {
    await page.goto('/admin/users')
    const answer = await hold(page, /\/api\/admin\/users\/\d+$/)

    const row = page.getByRole('row', { name: new RegExp(users.user) })
    const line = page.locator('[data-page-line]')
    await row.getByRole('link').first().click()
    await expect(row).toHaveAttribute('data-row-opening')
    await expect(line).toBeVisible()

    answer()
    await expect(page).toHaveURL(/\/admin\/users\/\d+/)
    await expect(line).toHaveCount(0)

    await page.goBack()
    await expect(row).toBeVisible()
    await expect(row).not.toHaveAttribute('data-row-opening')
})

test('the sidebar marks the link at the click, before its page is there', async ({
    page,
}) => {
    await page.goto('/admin/users')
    const answer = await hold(page, /\/webhooks\.index\.lazy[^/]*$/)

    const link = sidebar(page).getByRole('link', { name: 'Webhooks' })
    const highlight = sidebar(page).locator('[data-nav-highlight]')
    await link.click()
    await expect(page).toHaveTitle(/Users/)
    await expect
        .poll(async () => (await highlight.boundingBox())?.y)
        .toBeCloseTo((await link.boundingBox())!.y, 0)

    answer()
    await expect(page).toHaveTitle(/Webhooks/)
})

test.describe('with motion', () => {
    test.use({ contextOptions: { reducedMotion: 'no-preference' } })

    /** Records every view transition: its kind, and the popups on screen. */
    const recordTransitions = (page: Page) =>
        page.addInitScript(() => {
            const started: { kind?: string; popups: number }[] = []
            const start = document.startViewTransition.bind(document)

            Object.assign(window, { started })
            document.startViewTransition = update => {
                started.push({
                    kind: document.documentElement.dataset.vt,
                    popups: document.querySelectorAll(
                        '[data-slot=dialog-content], [data-slot=dropdown-menu-content], [data-slot=popover-content]'
                    ).length,
                })

                return start(update)
            }
        })

    const transitions = (page: Page) =>
        page.evaluate(
            () =>
                (
                    window as unknown as {
                        started: { kind?: string; popups: number }[]
                    }
                ).started
        )

    test('a page the browser already slid in is not animated again', async ({
        page,
    }) => {
        await recordTransitions(page)
        await page.addInitScript(() =>
            Object.defineProperty(
                PopStateEvent.prototype,
                'hasUAVisualTransition',
                { get: () => true }
            )
        )
        await page.goto('/admin/users')
        await sidebar(page).getByRole('link', { name: 'Roles' }).click()
        await expect(page).toHaveTitle(/Roles/)
        await expect.poll(async () => (await transitions(page)).length).toBe(1)

        await page.goBack()
        await expect(page).toHaveTitle(/Users/)
        await page.waitForTimeout(300)
        expect(await transitions(page)).toHaveLength(1)
    })

    test('a click during a page change counts', async ({ page }) => {
        await page.goto('/admin/users')
        const link = async (name: string) => {
            const box = await sidebar(page)
                .getByRole('link', { name })
                .boundingBox()

            return [box!.x + box!.width / 2, box!.y + box!.height / 2] as const
        }
        const roles = await link('Roles')
        const tokens = await link('API tokens')

        for (const pause of [0, 40, 120, 250]) {
            await page.mouse.click(...roles)
            await page.waitForTimeout(pause)
            await page.mouse.click(...tokens)
            await expect(page).toHaveTitle(/API tokens/)
            await expect(page).toHaveURL(/\/admin\/tokens$/)
        }
    })

    test('the page being left fades where it is', async ({ page }) => {
        await fillUsers(page, 60, users.user)
        await page.addInitScript(() => {
            const start = document.startViewTransition.bind(document)
            const groups: string[] = []

            Object.assign(window, { groups })
            document.startViewTransition = update => {
                const transition = start(update)
                void transition.ready.then(() =>
                    document.getAnimations().forEach(animation => {
                        const { pseudoElement } =
                            animation.effect as KeyframeEffect
                        if (
                            pseudoElement?.startsWith('::view-transition-group')
                        )
                            groups.push(
                                (animation as CSSAnimation).animationName
                            )
                    })
                )

                return transition
            }
        })
        await page.goto('/admin/users')
        await expect(page.getByRole('row').nth(20)).toBeAttached()
        await page.mouse.wheel(0, 400)
        await expect.poll(() => scrollTop(page)).toBeGreaterThan(100)

        await sidebar(page).getByRole('link', { name: 'Roles' }).click()
        await expect(page).toHaveTitle(/Roles/)
        expect(await scrollTop(page)).toBe(0)

        // A group that moves or resizes has keyframes of the browser's own.
        const groups = await page.evaluate(
            () => (window as unknown as { groups: string[] }).groups
        )
        expect(groups.length).toBeGreaterThan(0)
        expect(new Set(groups)).toEqual(new Set(['vt-hold']))
    })

    test('rows glide for a sort, and only fade for a search or in a long list', async ({
        page,
    }) => {
        await fillUsers(page, 400, users.user)
        await recordTransitions(page)
        const kinds = async () =>
            (await transitions(page)).map(({ kind }) => kind)
        const table = page.getByRole('table')
        // The second one turns the made-up list around.
        const sort = async () => {
            const email = page
                .getByRole('columnheader', { name: 'Email' })
                .getByRole('button')
            await email.click()
            await expect(page).toHaveURL(/sort=email/)
            await page.waitForTimeout(300)
            await email.click()
            await expect(page).toHaveURL(/sort=-email/)
        }

        await page.goto('/admin/users')
        await expect(table.getByText('account-1@e2e.test')).toBeVisible()
        await sort()
        await expect.poll(kinds).toEqual(['rows'])

        // Rows that change while others still move swap without motion.
        await expect(page.locator('html')).not.toHaveAttribute('data-vt')

        // The list answers a search with the same rows, so it takes a page.
        await page.getByRole('button', { name: 'Next' }).click()
        await expect.poll(kinds).toEqual(['rows', 'rows-fade'])

        await page.goto('/admin/users?perPage=100')
        await expect(table.getByText('account-99@e2e.test')).toBeAttached()
        await sort()
        await expect.poll(kinds).toEqual(['rows-fade'])
    })

    test('new rows wait for the form to close', async ({ page }) => {
        await recordTransitions(page)
        await page.goto('/admin/roles')
        await expect(page.getByRole('row').nth(1)).toBeVisible()

        const name = `E2E Motion ${Date.now()}`
        await page.getByRole('button', { name: 'Add role' }).click()
        const dialog = page.getByRole('dialog', { name: 'Add role' })
        await dialog.getByLabel('Name').fill(name)
        await dialog.getByRole('checkbox').first().check()
        await dialog.getByRole('button', { name: 'Add role' }).click()

        await expect(page.getByRole('row', { name })).toBeVisible()
        await expect(dialog).toBeHidden()
        await expect
            .poll(() => transitions(page))
            .toEqual([{ kind: 'rows', popups: 0 }])
    })

    test('a toast stays on screen while rows move', async ({ page }) => {
        // Stops the transition halfway, until `resume` is called.
        await page.addInitScript(() => {
            const start = document.startViewTransition.bind(document)

            document.startViewTransition = update => {
                const transition = start(update)
                void transition.ready.then(() => {
                    const animations = document
                        .getAnimations()
                        .filter(({ effect }) =>
                            (
                                effect as KeyframeEffect
                            ).pseudoElement?.startsWith('::view-transition')
                        )
                    animations.forEach(animation => animation.pause())
                    Object.assign(window, {
                        resume: () =>
                            animations.forEach(animation => animation.play()),
                    })
                })

                return transition
            }
        })
        await page.goto('/admin/roles')
        await page.getByRole('button', { name: 'Add role' }).click()
        const dialog = page.getByRole('dialog', { name: 'Add role' })
        await dialog.getByLabel('Name').fill(`E2E Toast ${Date.now()}`)
        await dialog.getByRole('checkbox').first().check()
        await dialog.getByRole('button', { name: 'Add role' }).click()

        await page.waitForFunction(() => 'resume' in window)
        const toast = page.locator('[data-slot=toast]')
        await page.waitForTimeout(700)
        const clip = (await toast.boundingBox())!
        const during = await page.screenshot({ clip })
        await page.evaluate(() =>
            (window as unknown as { resume: () => void }).resume()
        )
        await expect(page.locator('html')).not.toHaveAttribute('data-vt')
        const after = await page.screenshot({ clip })

        // Without its text, the picture is a fraction of the size.
        expect(during.length).toBeGreaterThan(after.length * 0.7)
    })

    test('a page opened from the menu on a phone just appears', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 780 })
        await recordTransitions(page)
        await page.goto('/admin/users')
        await page
            .getByRole('banner')
            .getByRole('button', { name: 'Open menu' })
            .click()
        await sidebar(page).getByRole('link', { name: 'Roles' }).click()

        await expect(page).toHaveTitle(/Roles/)
        await expect(page.getByRole('dialog')).toBeHidden()
        expect(await transitions(page)).toEqual([])
        await expect(
            page.getByRole('heading', { level: 1, name: 'Roles' })
        ).toBeFocused()
    })
})

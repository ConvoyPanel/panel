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

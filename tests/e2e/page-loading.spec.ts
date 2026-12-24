import { Page, expect, test } from '@playwright/test'

import { storageState } from './support/users'

const sidebar = (page: Page) => page.getByRole('navigation', { name: 'Main' })

/** The Webhooks page's script, in a build and from the dev server. */
const WEBHOOKS_PAGE = /\/webhooks\.index\.lazy[^/]*$/

/**
 * Takes the Webhooks page's file away, as an upgrade does. A document loaded
 * after that asks for the new build, whose files are there.
 */
const upgrade = async (page: Page, { broken = false } = {}) => {
    let isOld = true
    page.on('request', request => {
        if (request.isNavigationRequest() && !broken) isOld = false
    })
    await page.route(WEBHOOKS_PAGE, route =>
        isOld
            ? route.fulfill({ status: 404, body: 'Not found' })
            : route.fallback()
    )
}

/** Counts how often the tab loads a document. */
const countLoads = (page: Page) => {
    const loads: string[] = []
    page.on('domcontentloaded', () => loads.push(page.url()))

    return loads
}

test.describe('signed in', () => {
    test.use({ storageState: storageState('superadmin') })

    test('a tab from before an upgrade reloads at the page that was clicked', async ({
        page,
    }) => {
        await page.goto('/admin')
        await expect(sidebar(page)).toBeVisible()

        const loads = countLoads(page)
        await upgrade(page)
        await sidebar(page).getByRole('link', { name: 'Webhooks' }).click()

        await expect(page).toHaveURL(/\/admin\/webhooks$/)
        await expect(page).toHaveTitle(/Webhooks/)
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
        expect(loads).toHaveLength(1)
    })

    test('hovering a link whose page is gone does nothing', async ({
        page,
    }) => {
        await page.goto('/admin')
        await expect(sidebar(page)).toBeVisible()

        const loads = countLoads(page)
        await upgrade(page)

        const failed = page.waitForResponse(
            response => response.status() === 404
        )
        await sidebar(page).getByRole('link', { name: 'Webhooks' }).hover()
        await failed
        await page.waitForTimeout(300)

        expect(loads).toHaveLength(0)
        await expect(
            page.getByRole('heading', { name: 'Dashboard' })
        ).toBeVisible()
    })

    test('a page that stays gone says so instead of reloading again', async ({
        page,
    }) => {
        await page.goto('/admin')
        await expect(sidebar(page)).toBeVisible()

        const loads = countLoads(page)
        await upgrade(page, { broken: true })
        await sidebar(page).getByRole('link', { name: 'Webhooks' }).click()

        await expect(
            page.getByRole('heading', { name: 'Couldn’t load this page' })
        ).toBeVisible()
        await expect(sidebar(page)).toBeVisible()
        expect(loads).toHaveLength(1)
    })

    test('without a connection the sidebar stays, and the page opens once it is back', async ({
        page,
        context,
    }) => {
        await page.goto('/admin')
        await expect(sidebar(page)).toBeVisible()

        await context.setOffline(true)
        await sidebar(page).getByRole('link', { name: 'Webhooks' }).click()

        await expect(
            page.getByRole('heading', { name: 'You’re offline' })
        ).toBeVisible()
        await expect(sidebar(page)).toBeVisible()

        await context.setOffline(false)

        await expect(page).toHaveTitle(/Webhooks/)
        await expect(
            page.getByRole('heading', { name: 'You’re offline' })
        ).toBeHidden()
    })

    // The command bar and the confirm dialog are fetched ahead of their first
    // use. One that didn't arrive took the whole page with it.
    test('a dialog that could not be fetched ahead leaves the page alone', async ({
        page,
    }) => {
        const dialogs = /\/(NavSearchDialog|ConfirmDialog)[^/]*$/
        await page.route(dialogs, route => route.abort('connectionreset'))
        const failed = Promise.all(
            ['NavSearchDialog', 'ConfirmDialog'].map(name =>
                page.waitForEvent('requestfailed', request =>
                    request.url().includes(`/${name}`)
                )
            )
        )

        await page.goto('/admin')
        await failed
        await page.waitForTimeout(300)

        await expect(sidebar(page)).toBeVisible()
        await expect(
            page.getByRole('heading', { name: 'Dashboard' })
        ).toBeVisible()
    })

    test('one lost request for the account keeps the address', async ({
        page,
    }) => {
        let lost = 0
        await page.route('**/api/client/v1/user', route =>
            lost++ === 0 ? route.abort('connectionreset') : route.fallback()
        )

        await page.goto('/admin/webhooks')

        await expect(sidebar(page)).toBeVisible()
        await expect(page).toHaveURL(/\/admin\/webhooks$/)
    })

    test('a panel that does not answer is not the sign-in page', async ({
        page,
    }) => {
        await page.route('**/api/client/v1/user', route =>
            route.fulfill({ status: 502, body: '' })
        )
        await page.goto('/admin/webhooks')

        await expect(
            page.getByRole('heading', { name: 'Couldn’t reach the panel' })
        ).toBeVisible({ timeout: 10_000 })
        await expect(page).toHaveURL(/\/admin\/webhooks$/)

        await page.unrouteAll()
        await page.getByRole('button', { name: 'Try again' }).click()

        await expect(sidebar(page)).toBeVisible()
        await expect(page).toHaveURL(/\/admin\/webhooks$/)
    })

    test('the sign-in page sends a signed-in account to the page it was for', async ({
        page,
    }) => {
        await page.goto('/auth/login?redirect=%2Fadmin%2Fusers%3Fquery%3De2e')

        await expect(page).toHaveURL(/\/admin\/users\?query=e2e$/)
        await expect(page.getByPlaceholder('Search users')).toHaveValue('e2e')
    })

    test('the sign-in page never leaves the panel', async ({ page }) => {
        await page.goto('/auth/login?redirect=%2F%09%2Fexample.com')

        await expect(page.getByText('Page not found')).toBeVisible()
        expect(new URL(page.url()).pathname).toBe('/example.com')
    })
})

test('a page opened signed out asks to sign in', async ({ page }) => {
    await page.goto('/admin/webhooks')

    await expect(page).toHaveURL(/\/auth\/login\?redirect=/)
    await expect(page.getByLabel('Email')).toBeVisible()
})

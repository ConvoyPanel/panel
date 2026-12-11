import { Page, expect, test } from '@playwright/test'

import { storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

/** The path and query of every API request the page sends from here on. */
const recordApiRequests = (page: Page) => {
    const requests: string[] = []

    page.on('request', request => {
        const url = new URL(request.url())

        if (url.pathname.startsWith('/api/')) {
            requests.push(decodeURIComponent(url.pathname + url.search))
        }
    })

    return requests
}

const expectNotFound = (page: Page) =>
    expect(page.getByRole('heading', { name: 'Page not found' })).toBeVisible()

// A segment that isn't a number never reaches the API, and one the API doesn't know comes back
// as its 404. Either way the page is the not-found page, not a layout of skeletons.
const missing = [
    '/admin/users/not-a-number',
    '/admin/users/999999',
    '/admin/nodes/abc',
    '/admin/nodes/999999',
    '/admin/servers/abc',
    '/admin/servers/999999',
    '/admin/ipam/abc',
    '/admin/ipam/999999',
    '/admin/storage/abc',
    '/admin/storage/999999',
    '/servers/not-a-real-uuid',
    '/servers/not-a-real-uuid/console',
]

for (const path of missing) {
    test(`${path} shows the not-found page`, async ({ page }) => {
        const requests = recordApiRequests(page)

        await page.goto(path)
        await expectNotFound(page)

        expect(requests.filter(request => request.includes('NaN'))).toEqual([])
    })
}

test('a user page with a bad id lists no one else’s servers or activity', async ({
    page,
}) => {
    const requests = recordApiRequests(page)

    await page.goto('/admin/users/not-a-number')
    await expectNotFound(page)

    expect(
        requests.filter(
            request =>
                request.startsWith('/api/admin/servers') ||
                request.startsWith('/api/admin/audit-logs')
        )
    ).toEqual([])
})

test('a server that does not exist is not polled', async ({ page }) => {
    const requests = recordApiRequests(page)

    await page.goto('/servers/not-a-real-uuid')
    await expectNotFound(page)
    // Polling starts with a request as the page mounts, so one would land well within this.
    await page.waitForTimeout(1_500)

    expect(requests.filter(request => request.endsWith('/state'))).toEqual([])
})

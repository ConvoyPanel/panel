import { type Page, expect, test } from '@playwright/test'

import { PASSWORD, storageState, users } from './support/users'

/**
 * A panel that `convoy restore` has just started, without the pause itself: it
 * would refuse what the other specs do.
 */
const pretendRestored = async (page: Page) => {
    let isPaused = true

    await page.route('**/api/admin/node-changes', route =>
        route.fulfill({
            json: {
                data: {
                    isPaused,
                    pausedAt: isPaused ? '2026-12-24T09:00:00Z' : null,
                    backupMadeAt: isPaused ? '2026-12-23T07:44:00Z' : null,
                },
            },
        })
    )
    await page.route('**/api/admin/node-changes/resume', route => {
        isPaused = false

        return route.fulfill({ status: 204 })
    })
    await page.route('**/api/admin/node-changes/comparison', route =>
        route.fulfill({
            json: {
                data: {
                    uncheckedNodes: [
                        { id: 2, displayName: 'pve-02', isUnreachable: true },
                    ],
                    missing: [
                        {
                            id: 1,
                            uuid: 'a',
                            name: 'web-01',
                            ownerName: 'Ada',
                            nodeId: 1,
                            nodeName: 'pve-01',
                            vmid: 104,
                            isReplaced: false,
                            change: null,
                        },
                    ],
                    unmanaged: [
                        {
                            nodeId: 1,
                            nodeName: 'pve-01',
                            vmid: 131,
                            name: 'api-gateway',
                            state: 'running',
                        },
                    ],
                    changing: [
                        { id: 2, name: 'mail', change: 'finish_migration' },
                        { id: 3, name: 'shop', change: 'finish_restore' },
                    ].map(server => ({
                        ...server,
                        uuid: server.name,
                        ownerName: 'Ada',
                        nodeId: 1,
                        nodeName: 'pve-01',
                        vmid: 110 + server.id,
                        isReplaced: false,
                    })),
                },
            },
        })
    )
}

test.describe('as an admin', () => {
    test.use({ storageState: storageState('superadmin') })

    test('a restored panel waits until the servers have been compared', async ({
        page,
    }) => {
        await pretendRestored(page)
        await page.goto('/admin/users')

        const notice = page.getByText('Changes to nodes are paused.')
        await expect(notice).toBeVisible()
        await page.getByRole('link', { name: 'Compare servers' }).click()

        await expect(
            page
                .getByRole('table', {
                    name: 'Servers in Convoy whose VM is gone',
                })
                .getByRole('row', { name: /web-01/ })
        ).toBeVisible()
        await expect(
            page.getByText(/^Not answering, so not compared: .*pve-02/)
        ).toBeVisible()
        await expect(
            page
                .getByRole('row', { name: /api-gateway/ })
                .getByRole('link', { name: 'Import' })
        ).toHaveAttribute('href', /guest=1(:|%3A)131/)

        const changing = page.getByRole('table', {
            name: 'Servers that Convoy changes when you continue',
        })
        await expect(changing.getByRole('row', { name: /mail/ })).toContainText(
            'Its migration is finished'
        )
        await expect(changing.getByRole('row', { name: /shop/ })).toContainText(
            'Its restore is finished'
        )

        await page.getByRole('button', { name: 'Continue' }).click()
        const question = page.getByRole('alertdialog')
        await expect(question).toContainText('2 differences are still open.')
        await question.getByRole('button', { name: 'Continue' }).click()

        await expect(page).toHaveURL(/\/admin\/servers$/)
        await expect(notice).toBeHidden()
    })

    test('the compare page is only there after a restore', async ({ page }) => {
        await page.goto('/admin/servers/compare')

        await expect(page).toHaveURL(/\/admin\/servers$/)
    })
})

test('signing in says that a passkey belongs to the old domain', async ({
    page,
}) => {
    await page.route('**/api/auth/login', route =>
        route.fulfill({ json: { two_factor: true } })
    )
    await page.route('**/api/auth/second-factor', route =>
        route.fulfill({
            json: {
                authenticator: false,
                passkey: false,
                recovery: true,
                old_passkey_address: 'cloud.example.org',
            },
        })
    )
    await page.goto('/auth/login')
    await page.getByLabel('Email').fill(users.user)
    await page.getByLabel('Password').fill(PASSWORD)
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()

    await expect(
        page.getByText('Your passkey only works on cloud.example.org')
    ).toBeVisible()
    await expect(page.getByLabel('Recovery code')).toBeFocused()
})

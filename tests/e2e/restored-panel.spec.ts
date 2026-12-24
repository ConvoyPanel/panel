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
                            guestLocations: [],
                        },
                        {
                            id: 5,
                            uuid: 'e',
                            name: 'moved',
                            ownerName: 'Ada',
                            nodeId: 1,
                            nodeName: 'pve-01',
                            vmid: 105,
                            isReplaced: true,
                            change: null,
                            guestLocations: [
                                {
                                    nodeId: 3,
                                    nodeName: 'pve-03',
                                    vmid: 205,
                                    state: 'running',
                                },
                            ],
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
                        {
                            id: 4,
                            name: 'interrupted',
                            change: 'undo_migration',
                            guestLocations: [
                                {
                                    nodeId: 3,
                                    nodeName: 'pve-03',
                                    vmid: 114,
                                    state: 'running',
                                },
                            ],
                        },
                    ].map(server => ({
                        guestLocations: [],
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

        const missing = page.getByRole('table', {
            name: 'Servers in Convoy whose VM is gone',
        })
        await expect(
            missing
                .getByRole('row', { name: /web-01/ })
                .getByRole('button', { name: 'Delete' })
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

        // VMs with the UUIDs of these two are on another node.
        for (const [row, place, guest, buttons] of [
            [
                missing.getByRole('row', { name: /moved/ }),
                /VM 205 on .*pve-03.* \(running\) has its UUID/,
                /guest=3(:|%3A)205/,
                ['Delete'],
            ],
            [
                changing.getByRole('row', { name: /interrupted/ }),
                /VM 114 on .*pve-03.* \(running\) has its UUID/,
                /guest=3(:|%3A)114/,
                [],
            ],
        ] as const) {
            await expect(row).toContainText(place)
            await expect(
                row.getByRole('link', { name: 'Import' })
            ).toHaveAttribute('href', guest)
            await expect(row.getByRole('button')).toHaveText(buttons)
        }

        await page.getByRole('button', { name: 'Continue' }).click()
        const question = page.getByRole('alertdialog')
        await expect(question).toContainText('4 differences are still open.')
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

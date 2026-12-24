import { type Page, expect, test } from '@playwright/test'

import { getData, readJson } from './support/api'
import {
    customerServer,
    mockState,
    patchServer,
    refuseState,
} from './support/customer-server'
import { LIMITS_SERVER, storageState } from './support/users'

const TIB = 1024 ** 4

/** On an open overview of a server that runs, which is flagged halfway. */
const expectLastReadingToGo = async (page: Page, flag: () => void) => {
    const running = page.getByText('Running', { exact: true })
    const restart = page.getByRole('button', { name: 'Restart' })
    await expect(running).toBeVisible()
    await expect(page.getByText('Uptime: 2 hours')).toBeVisible()
    await expect(page.getByText('10.0%', { exact: true })).toBeVisible()
    await expect(restart).toBeEnabled()

    flag()
    await expect(page.getByText('Unknown', { exact: true })).toBeVisible()
    await expect(running).toHaveCount(0)
    await expect(page.getByText(/^Uptime/)).toHaveCount(0)
    await expect(page.getByText('10.0%', { exact: true })).toHaveCount(0)
    await expect(restart).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Shut down' })).toBeDisabled()
}

test.describe('as a customer', () => {
    test.use({ storageState: storageState('user') })

    test('what waits for a restart is on every page, with the button', async ({
        page,
    }) => {
        let uptime = 90_000
        let waits = true
        let restarts = 0
        await mockState(page, () => ({
            uptime,
            lastPowerAction: waits
                ? null
                : {
                      command: 'restart',
                      requestedAt: '2026-12-24T10:00:00Z',
                      ok: true,
                      exitStatus: 'OK',
                  },
        }))
        await patchServer(page, () => ({
            isNodeUnreachable: false,
            memory: 2 * 1024 ** 3,
            pendingChanges: waits
                ? [
                      { change: 'hostname', changedAt: '2026-12-24T09:00:00Z' },
                      { change: 'memory', changedAt: '2026-12-24T09:00:00Z' },
                  ]
                : [],
        }))
        await page.route('**/api/client/v1/servers/*/power', route => {
            restarts += 1
            waits = false
            uptime = 5

            return route.fulfill({ status: 204, body: '' })
        })

        const server = await customerServer(page)
        const notice = page.getByText(
            /^Restart to apply the new hostname and 2.GiB.memory\.$/
        )
        for (const path of ['', '/security', '/networking', '/storage']) {
            await page.goto(`/servers/${server.uuidShort}${path}`)
            await expect(notice).toBeVisible()
        }

        // The overview has the button anyway, so the line has none there.
        await page.goto(`/servers/${server.uuidShort}`)
        await expect(notice).toBeVisible()
        await expect(page.getByRole('button', { name: 'Restart' })).toHaveCount(
            1
        )

        await page.goto(`/servers/${server.uuidShort}/security`)
        await page.getByRole('button', { name: 'Restart' }).click()
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Restart' })
            .click()
        await expect.poll(() => restarts).toBe(1)
        await expect(notice).toHaveCount(0)
        await page.unrouteAll({ behavior: 'ignoreErrors' })
    })

    test('Overview has the month’s bandwidth, and says what the limit does', async ({
        page,
    }) => {
        await mockState(page, () => ({}))
        let usage = 0.7 * 2 * TIB
        await patchServer(page, () => ({
            isNodeUnreachable: false,
            bandwidthUsage: usage,
            limits: { bandwidth: 2 * TIB },
            bandwidthResetsAt: '2027-01-23T00:00:00+00:00',
            effectiveOveragePenalty: { action: 'throttle', rate: 1_000_000 },
            diskSizes: [20 * 1024 ** 3, 100 * 1024 ** 3],
        }))

        const server = await customerServer(page)
        await page.goto(`/servers/${server.uuidShort}`)
        const card = page
            .locator('[data-slot=card]')
            .filter({ hasText: 'Starts over' })
            .last()
        await expect(card).toContainText('1.4\u00a0TiB')
        await expect(card).toContainText('of 2\u00a0TiB this month')
        await expect(card).toContainText('Starts over January 23')
        await expect(card).toContainText('Slows to 1\u00a0MB/s at the limit')
        await expect(page.getByText(/^20.GiB \+ 100.GiB$/)).toBeVisible()
        await expect(page.getByText(/^This server used its/)).toHaveCount(0)

        usage = 2.1 * TIB
        await page.reload()
        await expect(card).toContainText('Slowed to 1\u00a0MB/s until then')
        await expect(
            page.getByText(
                'This server used its 2\u00a0TiB. It runs at 1\u00a0MB/s until January 23.'
            )
        ).toBeVisible()
        await page.unrouteAll({ behavior: 'ignoreErrors' })
    })

    test('nothing waits for a node that doesn’t answer', async ({ page }) => {
        const server = await customerServer(page)
        await patchServer(page, () => ({
            isNodeUnreachable: true,
            powerState: null,
        }))
        await page.route(/\/api\/client\/v1\/servers(\?.*)?$/, async route => {
            const response = await route.fetch()
            const { data, ...rest } = await readJson(response)
            await route.fulfill({
                json: {
                    ...rest,
                    data: data.map((item: object) => ({
                        ...item,
                        isNodeUnreachable: true,
                        powerState: null,
                    })),
                },
            })
        })
        // Never answered, as while a request waits for its timeout.
        await page.route(
            /\/api\/client\/v1\/servers\/[\w-]+\/(state|statistics|resources)/,
            () => {}
        )

        await page.goto('/')
        const row = page.getByRole('row').filter({ hasText: server.name })
        await expect(row).toContainText('Node unreachable')

        await page.goto(`/servers/${server.uuidShort}`)
        await expect(page.getByText('Unknown', { exact: true })).toBeVisible()
        await expect(
            page.getByText(/^This server's node can't be reached/)
        ).toBeVisible()
        await expect(
            page.getByRole('button', { name: 'Open console' })
        ).toBeDisabled()
        await expect(page.getByText("Couldn't load usage history")).toHaveCount(
            4
        )
        await page.unrouteAll({ behavior: 'ignoreErrors' })
    })

    test('a server whose VM was replaced is unavailable, and says who to contact', async ({
        page,
    }) => {
        const server = await customerServer(page)
        const patch = {
            isNodeUnreachable: false,
            isGuestUnrecognized: true,
            powerState: null,
            pendingChanges: [
                { change: 'memory', changedAt: '2026-12-24T09:00:00Z' },
            ],
        }
        let isFlagged = false
        await patchServer(page, () =>
            isFlagged ? patch : { isNodeUnreachable: false }
        )
        await mockState(page, () => ({ powerState: 'running' }))
        await refuseState(page, 'guest_not_recognized', () => isFlagged)
        await page.route(/\/api\/client\/v1\/servers(\?.*)?$/, async route => {
            const response = await route.fetch()
            const { data, ...rest } = await readJson(response)
            await route.fulfill({
                json: {
                    ...rest,
                    data: data.map((item: object) => ({ ...item, ...patch })),
                },
            })
        })

        // The page is open and shows what the VM does when it's found out.
        const restart = page.getByRole('button', { name: 'Restart' })
        const line = page.getByText(
            "This server isn't available. Contact your provider."
        )
        await page.goto(`/servers/${server.uuidShort}`)
        await expect(page.getByText('Running', { exact: true })).toBeVisible()
        await expect(restart).toBeEnabled()

        isFlagged = true
        await expect(line).toBeVisible()
        await expect(page.getByText('Unknown', { exact: true })).toBeVisible()
        await expect(page.getByText('Running', { exact: true })).toHaveCount(0)
        await expect(page.getByText(/^Restart to apply/)).toHaveCount(0)
        await expect(restart).toBeDisabled()
        for (const name of ['Shut down', 'Open console']) {
            await expect(page.getByRole('button', { name })).toBeDisabled()
        }

        await page.goto(`/servers/${server.uuidShort}/networking`)
        await expect(line).toBeVisible()

        await page.goto('/')
        const row = page.getByRole('row').filter({ hasText: server.name })
        await expect(row).toContainText('Unavailable')
        await expect(row).toContainText(
            "This server isn't available. Contact your provider."
        )
        await page.unrouteAll({ behavior: 'ignoreErrors' })
    })

    test('a server whose VM is gone shows nothing of what it last did', async ({
        page,
    }) => {
        const server = await customerServer(page)
        let isFlagged = false
        await patchServer(page, () => ({
            isNodeUnreachable: false,
            pendingChanges: [
                { change: 'memory', changedAt: '2026-12-24T09:00:00Z' },
            ],
            ...(isFlagged && { isGuestMissing: true, powerState: null }),
        }))
        await mockState(page, () => ({ uptime: 7200 }))
        await refuseState(page, 'guest_missing', () => isFlagged)

        await page.goto(`/servers/${server.uuidShort}`)
        await expectLastReadingToGo(page, () => {
            isFlagged = true
        })
        await expect(
            page.getByText("This server isn't available", { exact: true })
        ).toBeVisible()
        await expect(page.getByText(/^Restart to apply/)).toHaveCount(0)
        await expect(
            page.getByRole('button', { name: 'Open console' })
        ).toBeDisabled()
        await page.unrouteAll({ behavior: 'ignoreErrors' })
    })

    for (const pending of ['isNetworkPending', 'isSwitchPending']) {
        test(`a server that must stay off can't be started, and says who to contact: ${pending}`, async ({
            page,
        }) => {
            const server = await customerServer(page)
            const path = `/servers/${server.uuidShort}`
            let powerState: 'running' | 'stopped' = 'stopped'
            let isPending = true
            await mockState(page, () => ({ powerState }))
            await patchServer(page, () => ({
                isNodeUnreachable: false,
                lifecycle: 'migration_failed',
                [pending]: isPending,
                pendingChanges: [
                    { change: 'memory', changedAt: '2026-12-24T09:00:00Z' },
                ],
                addressChange: {
                    changedAt: '2026-12-24T09:00:00Z',
                    addresses: [{ from: '10.0.0.4', to: '10.0.1.4' }],
                    ports: [],
                },
            }))
            const button = (name: string) =>
                page.getByRole('button', { name, exact: true })
            const line = page.getByText(
                "This server can't be started right now. Contact your provider."
            )
            const others = page.getByText(
                /addresses changed on|^Restart to apply/
            )

            await page.goto(path)
            await expect(line).toBeVisible()
            await expect(button('Start')).toBeDisabled()
            await expect(others).toHaveCount(0)

            const viewport = page.viewportSize()!
            await page.setViewportSize({ width: 390, height: 844 })
            await expect(button('Start')).toBeDisabled()
            await page.setViewportSize(viewport)

            await page.goto(`${path}/networking`)
            await expect(line).toBeVisible()
            await expect(others).toHaveCount(0)

            await page.goto(`${path}/console?type=novnc`)
            await expect(line).toBeVisible()
            await expect(button('Start')).toHaveCount(0)

            // One that still runs can be shut down, but not restarted.
            powerState = 'running'
            await page.goto(path)
            await expect(button('Shut down')).toBeEnabled()
            await expect(button('Restart')).toBeDisabled()
            await expect(
                page.getByText(
                    "This server can't be restarted right now. Contact your provider."
                )
            ).toBeVisible()
            await expect(line).toHaveCount(0)

            powerState = 'stopped'
            isPending = false
            await page.reload()
            await expect(button('Start')).toBeEnabled()
            await expect(others).toHaveCount(2)
            await expect(line).toHaveCount(0)
            await page.unrouteAll({ behavior: 'ignoreErrors' })
        })
    }
})

test.describe('as an admin', () => {
    test.use({ storageState: storageState('superadmin') })

    const openServer = async (
        page: Page,
        patch: () => Record<string, unknown>
    ) => {
        await page.route(
            url => /\/api\/admin\/servers\/\d+$/.test(url.pathname),
            async route => {
                const response = await route.fetch()
                const { data } = await readJson(response)
                await route.fulfill({ json: { data: { ...data, ...patch() } } })
            }
        )
        const [server] = await getData(
            page,
            `/api/admin/servers?filter[name]=${encodeURIComponent(LIMITS_SERVER)}`
        )
        await page.goto(`/admin/servers/${server.id}`)
    }

    test('a suspension has a reason, and says who did it', async ({ page }) => {
        let suspended = false
        let sent: Record<string, unknown> | undefined
        await page.route('**/settings/suspend', route => {
            sent = route.request().postDataJSON()
            suspended = true

            return route.fulfill({ status: 204, body: '' })
        })
        await openServer(page, () =>
            suspended
                ? {
                      suspendedAt: '2026-12-23T09:14:00+00:00',
                      suspensionReason: 'Invoice 1042 is unpaid.',
                      suspendedBy: 'Anna Smith',
                  }
                : { suspendedAt: null, isNodeUnreachable: false }
        )

        await page.getByRole('button', { name: 'More actions' }).click()
        await page.getByRole('menuitem', { name: 'Suspend' }).click()
        const dialog = page.getByRole('dialog', { name: /^Suspend/ })
        await dialog.getByLabel('Reason').fill('Invoice 1042 is unpaid.')
        // This panel has no mail server, so there's nothing to tick.
        await expect(dialog.getByRole('checkbox')).toHaveCount(0)
        await dialog.getByRole('button', { name: 'Suspend' }).click()

        await expect(
            page.getByText(
                /^Suspended by .*Anna Smith.* on Dec 23.*Invoice 1042/
            )
        ).toBeVisible()
        await expect(
            page.getByRole('button', { name: 'Unsuspend' })
        ).toBeVisible()
        expect(sent).toEqual({
            reason: 'Invoice 1042 is unpaid.',
            send_email: false,
        })
        await page.unrouteAll({ behavior: 'ignoreErrors' })
    })

    test('a missing VM can be imported from another node, restored or deleted', async ({
        page,
    }) => {
        const found = { nodeId: 2, nodeName: 'us-west', vmid: 162 }
        const copy = { nodeId: 3, nodeName: 'us-east-2', vmid: 9001 }
        let guestLocations: object[] = [{ ...found, state: 'running' }]
        await openServer(page, () => ({
            isNodeUnreachable: false,
            isGuestMissing: true,
            flagReason: 'guest_missing',
            flagProperties: { vmid: 161, node: 'us-east' },
            vmid: 161,
            node: { id: 1, displayName: 'us-east' },
            guestLocations,
        }))

        const notice = page.getByRole('alert').filter({ hasText: 'VM' })
        const importLink = notice.getByRole('link', { name: 'Import' })
        const expectOtherWays = async () => {
            await expect(notice).toContainText("This server's VM is gone")
            await expect(
                notice.getByRole('link', { name: 'Restore a backup' })
            ).toBeVisible()
            await expect(
                notice.getByRole('button', { name: 'Delete server' })
            ).toBeVisible()
        }

        await expect(notice).toContainText(
            /VM 161 is no longer on .*us-east.*\. VM 162 on .*us-west.* \(running\) has this server's UUID\. Check that it's the current one/
        )
        await expect(notice).not.toContainText('Restore a backup, or')
        await expect(importLink).toHaveAttribute('href', /guest=2(:|%3A)162/)
        await expectOtherWays()

        // One of them is a backup that somebody restored by hand.
        guestLocations = [
            { ...found, state: 'running' },
            { ...copy, state: 'stopped' },
        ]
        await page.reload()

        await expect(notice).toContainText(
            /VM 162 on .*us-west.* \(running\) and VM 9001 on .*us-east-2.* \(stopped\) have this server's UUID\. Check which one is current/
        )
        await expect(importLink).toHaveAttribute('href', /import$/)
        await expectOtherWays()

        guestLocations = []
        await page.reload()

        await expectOtherWays()
        await expect(importLink).toHaveCount(0)
        await expect(notice).not.toContainText('UUID')

        // What happens to its backups is for the dialog to say.
        await notice.getByRole('button', { name: 'Delete server' }).click()
        const dialog = page.getByRole('dialog')
        await expect(dialog).toContainText(
            'Otherwise its backups are deleted too.'
        )
        await dialog
            .getByRole('checkbox', { name: 'Keep the VM on Proxmox' })
            .click()
        await expect(dialog).toContainText(
            'Its backups stay on their storage, but Convoy no longer lists them.'
        )
        await page.unrouteAll({ behavior: 'ignoreErrors' })
    })

    for (const [what, code, flag] of [
        ['is gone', 'guest_missing', { isGuestMissing: true }],
        ['was replaced', 'guest_not_recognized', { isGuestUnrecognized: true }],
    ] as const) {
        test(`a server whose VM ${what} shows nothing of what it last did`, async ({
            page,
        }) => {
            let isFlagged = false
            await mockState(page, () => ({ uptime: 7200 }))
            await refuseState(page, code, () => isFlagged)
            await openServer(page, () => ({
                isNodeUnreachable: false,
                suspendedAt: null,
                ...(isFlagged && { ...flag, powerState: null }),
            }))

            await expectLastReadingToGo(page, () => {
                isFlagged = true
            })
            await page.unrouteAll({ behavior: 'ignoreErrors' })
        })
    }
})

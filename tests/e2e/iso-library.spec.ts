import { type Page, expect, test } from '@playwright/test'

import { VncServer, mockSessions, routeDisplay } from './support/console'
import {
    customerServer,
    finishedAction,
    mockState,
    patchServer,
    pendingAction,
} from './support/customer-server'
import { storageState } from './support/users'

test.use({ storageState: storageState('user') })

type MountState = 'copying' | 'failed' | 'at_restart' | 'mounted'

const COPYING = "Copying to the server's node."
const WAITING = 'Waiting for the server to start'

/**
 * A running server and one ISO. Mounting it answers `answer`; where it is after
 * that is up to the test.
 */
const openLibrary = async (
    page: Page,
    answer: MountState,
    size = 700 * 1024 ** 2
) => {
    const world = {
        mount: null as MountState | null,
        isRestartPending: false,
        restart: 'none' as 'none' | 'going' | 'done',
        sentRestart: null as boolean | null,
    }
    await mockState(page, () => ({
        powerState: world.restart === 'going' ? 'stopped' : 'running',
        pendingPowerAction:
            world.restart === 'going' ? pendingAction('restart') : null,
        lastPowerAction:
            world.restart === 'done' ? finishedAction('restart') : null,
    }))
    await page.route(
        '**/api/client/v1/servers/*/settings/hardware/isos',
        route =>
            route.fulfill({
                json: {
                    data: [
                        {
                            uuid: 'debian',
                            name: 'Debian 13 netinst',
                            size,
                            is_admin_only: false,
                            mounted:
                                world.mount === 'mounted' ||
                                world.mount === 'at_restart',
                            state: world.mount,
                            is_restart_pending: world.isRestartPending,
                            error: null,
                        },
                    ],
                },
            })
    )
    await page.route(
        '**/api/client/v1/servers/*/settings/hardware/isos/debian/mount',
        route => {
            const { restart } = route.request().postDataJSON()
            world.sentRestart = restart
            world.mount =
                answer === 'copying' || restart ? answer : 'at_restart'
            if (answer === 'copying') world.isRestartPending = restart
            else if (restart) world.restart = 'going'

            return route.fulfill({ json: { data: { state: world.mount } } })
        }
    )
    const sessions = await mockSessions(page, 'novnc')
    await routeDisplay(page, socket =>
        world.restart === 'going'
            ? socket.close({ code: 1011, reason: 'VM 163 not running' })
            : new VncServer(socket, 640, 400)
    )

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}/iso-library`)

    return { world, sessions, server }
}

/** The node has the ISO, and the server has just been told to restart. */
const finishCopy = (world: {
    mount: MountState | null
    isRestartPending: boolean
    restart: string
}) => {
    world.mount = 'at_restart'
    world.isRestartPending = false
    world.restart = 'going'
}

const mount = async (page: Page, button: string) => {
    await page.getByRole('button', { name: 'Mount', exact: true }).click()
    const dialog = page.getByRole('alertdialog')
    await dialog.getByRole('button', { name: button }).click()
    await expect(dialog).toBeHidden()
}

test.afterEach(({ page }) => page.unrouteAll({ behavior: 'ignoreErrors' }))

test('Mount and restart opens a console that waits for the server', async ({
    page,
}) => {
    const { world, sessions } = await openLibrary(page, 'mounted')
    await mount(page, 'Mount and restart')

    await expect(page).toHaveURL(/\/console\?type=novnc/)
    await expect(page.getByText(WAITING)).toBeVisible()
    expect(sessions.count).toBe(0)

    world.restart = 'done'
    await expect(page.getByRole('button', { name: 'Paste text' })).toBeEnabled()
})

test('the console opens once a copied ISO is there, for who stays on the page', async ({
    page,
}) => {
    const { world, sessions } = await openLibrary(page, 'copying')
    await mount(page, 'Mount and restart')

    await expect(page.getByText(COPYING)).toContainText(
        'Stay on this page and the console opens then.'
    )
    await page.waitForTimeout(3_500)
    await expect(page).toHaveURL(/iso-library/)

    finishCopy(world)
    await expect(page).toHaveURL(/\/console\?type=novnc/)
    await expect(page.getByText(WAITING)).toBeVisible()
    expect(sessions.count).toBe(0)
    world.restart = 'done'
    await expect(page.getByRole('button', { name: 'Paste text' })).toBeEnabled()
})

test('an ISO is only mounted while the server must stay off', async ({
    page,
}) => {
    await patchServer(page, () => ({ isNetworkPending: true }))
    const { world } = await openLibrary(page, 'mounted')
    await page.getByRole('button', { name: 'Mount', exact: true }).click()

    await expect(page.getByText('ISO mounted')).toBeVisible()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    expect(world.sentRestart).toBe(false)
})

test('an ISO whose size nobody knows has none', async ({ page }) => {
    await openLibrary(page, 'mounted', 0)

    await expect(page.getByRole('cell', { name: 'Unknown' })).toBeVisible()
    await expect(page.getByText('0 B')).toHaveCount(0)
})

test('an ISO is only mounted while the server is paused', async ({ page }) => {
    const { world } = await openLibrary(page, 'mounted')
    await mockState(page, () => ({ powerState: 'paused' }))
    await page.getByRole('button', { name: 'Mount', exact: true }).click()

    await expect(page.getByText('ISO mounted')).toBeVisible()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    expect(world.sentRestart).toBe(false)
})

test('the ISO library shows a restart that somebody else waits for', async ({
    page,
}) => {
    const { world } = await openLibrary(page, 'copying')
    await mount(page, 'Mount and restart')
    await expect(page.getByText(COPYING)).toBeVisible()

    // The console was promised to the page before.
    await page.reload()
    await expect(page.getByText(COPYING)).toBeVisible()
    await expect(page.getByText('Stay on this page')).toHaveCount(0)

    finishCopy(world)
    await expect(page.getByText('Mounted at the next restart')).toBeVisible()
    world.restart = 'done'
    world.mount = 'mounted'
    await expect(page.getByText('Mounted', { exact: true })).toBeVisible()
    await expect(page).toHaveURL(/iso-library/)
})

test('a canceled copy opens nothing', async ({ page }) => {
    const { world } = await openLibrary(page, 'copying')
    await page.route('**/isos/debian/unmount', route => {
        world.mount = null
        world.isRestartPending = false

        return route.fulfill({ status: 204 })
    })
    await mount(page, 'Mount and restart')
    await page.getByRole('button', { name: 'Cancel' }).click()
    await expect(page.getByText(COPYING)).toBeHidden()

    await mount(page, 'Only mount')
    expect(world.sentRestart).toBe(false)
    world.mount = 'mounted'
    await expect(page.getByText('Mounted', { exact: true })).toBeVisible()
    await expect(page).toHaveURL(/iso-library/)
})

test('Storage sees the restart that mounts an ISO', async ({ page }) => {
    let state: MountState = 'at_restart'
    await mockState(page, () => ({}))
    await page.route('**/hardware/storage', route =>
        route.fulfill({
            json: {
                data: {
                    devices: [
                        {
                            interface: 'ide2',
                            media: 'cdrom',
                            volume: 'local:iso/debian-13.iso',
                            media_name: 'Debian 13 netinst',
                            is_cloudinit_drive: false,
                            size: 700 * 1024 ** 2,
                            format: 'raw',
                            is_emulating_ssd: false,
                            is_included_in_backup: false,
                            is_readonly: false,
                            discard_mode: null,
                            is_io_thread_enabled: false,
                        },
                    ],
                    boot_order: ['ide2'],
                },
            },
        })
    )
    await page.route('**/hardware/media', route =>
        route.fulfill({
            json: {
                data: [
                    {
                        drive: 'ide2',
                        name: 'Debian 13 netinst',
                        size: 700 * 1024 ** 2,
                        state,
                    },
                ],
            },
        })
    )
    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}/storage`)

    await expect(
        page.getByRole('cell', { name: 'Mounted at the next restart' })
    ).toBeVisible()
    state = 'mounted'
    await expect(
        page.getByRole('cell', { name: 'Starts first until you eject it' })
    ).toBeVisible()
})

import { devices, expect, test } from '@playwright/test'

import {
    customerServer,
    finishedAction,
    mockState,
    patchServer,
} from './support/customer-server'
import { storageState } from './support/users'

test.use({ storageState: storageState('user') })

const GIB = 1024 ** 3

test('a stopped server starts without a question, and says so', async ({
    page,
}) => {
    let command: string | undefined
    let isUp = false
    await mockState(page, () =>
        command
            ? {
                  // As a node answers right after: the task is done, and the
                  // reading is from before it.
                  powerState: isUp ? 'running' : 'stopped',
                  lastPowerAction: {
                      command: 'start',
                      requestedAt: new Date().toISOString(),
                      ok: true,
                      exitStatus: 'OK',
                  },
              }
            : { powerState: 'stopped', uptime: 0 }
    )
    await page.route('**/api/client/v1/servers/*/power', route => {
        command = route.request().postDataJSON().command

        return route.fulfill({ status: 204 })
    })

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}`)
    await page.getByRole('button', { name: 'Start', exact: true }).click()

    await expect.poll(() => command).toBe('start')
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    // Not back to Stopped while the node's reading catches up.
    const starting = page.getByRole('button', { name: 'Starting' })
    await expect(starting).toBeVisible()
    await page.waitForTimeout(3_000)
    await expect(starting).toBeVisible()
    isUp = true
    await expect(page.getByText('Running', { exact: true })).toBeVisible()
})

test('a paused server says so and is resumed', async ({ page }) => {
    let command: string | undefined
    await mockState(page, () =>
        command
            ? { lastPowerAction: finishedAction('resume') }
            : { powerState: 'paused' }
    )
    await page.route('**/api/client/v1/servers/*/power', route => {
        command = route.request().postDataJSON().command

        return route.fulfill({ status: 204 })
    })

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}`)
    const main = page.getByRole('main')
    await expect(main.getByText('Paused', { exact: true })).toBeVisible()
    // Proxmox refuses both for a paused server.
    await expect(main.getByRole('button', { name: 'Restart' })).toHaveCount(0)
    await expect(main.getByRole('button', { name: 'Shut down' })).toHaveCount(0)

    await main.getByRole('button', { name: 'More actions' }).click()
    await expect(
        page.getByRole('menuitem', { name: 'Force off' })
    ).toBeEnabled()
    await page.keyboard.press('Escape')

    await main.getByRole('button', { name: 'Resume', exact: true }).click()
    await expect.poll(() => command).toBe('resume')
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await expect(main.getByText('Running', { exact: true })).toBeVisible()
    await expect(main.getByRole('button', { name: 'Restart' })).toBeVisible()
    await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('a question beside its button can be answered with no', async ({
    page,
}) => {
    await mockState(page, () => ({}))
    let sent = false
    await page.route('**/api/client/v1/servers/*/power', route => {
        sent = true

        return route.fulfill({ status: 204 })
    })

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}`)
    const restart = page.getByRole('button', { name: 'Restart', exact: true })
    await restart.click()

    const card = page.getByRole('alertdialog')
    const cancel = card.getByRole('button', { name: 'Cancel' })
    const confirm = card.getByRole('button', { name: 'Restart' })
    await expect(cancel).toBeVisible()
    await expect(card).toBeFocused()

    // Side by side, half of the card each.
    const [left, right] = [
        (await cancel.boundingBox())!,
        (await confirm.boundingBox())!,
    ]
    expect(left.y).toBe(right.y)
    expect(left.x + left.width).toBeLessThan(right.x)
    expect(Math.abs(left.width - right.width)).toBeLessThan(2)

    // Tab goes round the two and stays in the card.
    await page.keyboard.press('Tab')
    await expect(cancel).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(confirm).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(cancel).toBeFocused()
    await page.keyboard.press('Shift+Tab')
    await expect(confirm).toBeFocused()

    await cancel.click()
    await expect(card).toHaveCount(0)
    await expect(restart).toBeFocused()
    expect(sent).toBe(false)
})

test('a nearly full disk is red on Overview', async ({ page }) => {
    await mockState(page, () => ({}))
    await page.route('**/api/client/v1/servers/*/resources', route =>
        route.fulfill({
            json: {
                data: { used_bytes: 7.3 * GIB, total_bytes: 7.4 * GIB },
            },
        })
    )

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}`)

    const used = page.getByText('7.3', { exact: true })
    await expect(used).toHaveClass(/text-destructive/)
})

test('a wrong nameserver is named under its field', async ({ page }) => {
    let sent = false
    await page.route('**/api/client/v1/servers/*/settings/network', route => {
        if (route.request().method() !== 'GET') sent = true

        return route.fulfill({ json: { data: { nameservers: ['9.9.9.9'] } } })
    })

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}/networking`)

    const field = page.getByRole('textbox', { name: 'Nameserver 1' })
    await field.fill('1.1.1')
    const card = page.locator('[data-slot=card]').filter({ has: field }).last()
    await card.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByText("1.1.1 isn't an IP address.")).toBeVisible()
    expect(sent).toBe(false)

    await field.fill('1.1.1.1')
    await expect(page.getByText("isn't an IP address.")).toHaveCount(0)
    await card.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => sent).toBe(true)
})

test('a port forward the firewall blocks says so before it is added', async ({
    page,
}) => {
    await page.route('**/api/client/v1/servers/*/port-forwards', route =>
        route.fulfill({
            json: {
                data: {
                    unavailableReason: null,
                    rangeStart: 20000,
                    rangeEnd: 20999,
                    limit: null,
                    publicAddress: '192.0.2.1',
                    privateAddress: '10.0.0.2',
                    forwards: [],
                },
            },
        })
    )
    await page.route('**/api/client/v1/servers/*/firewall/options', route =>
        route.fulfill({
            json: {
                data: {
                    isEnabled: true,
                    hasIpFilter: true,
                    inboundPolicy: 'DROP',
                    outboundPolicy: 'ACCEPT',
                    inboundLogLevel: 'nolog',
                    outboundLogLevel: 'nolog',
                    digest: null,
                    isEnforced: true,
                },
            },
        })
    )
    await page.route('**/api/client/v1/servers/*/firewall/rules', route =>
        route.fulfill({
            json: {
                data: [
                    {
                        position: 0,
                        direction: 'in',
                        action: 'ACCEPT',
                        isEnabled: true,
                        macro: null,
                        protocol: 'tcp',
                        sourceAddress: null,
                        destinationAddress: null,
                        sourcePort: null,
                        destinationPort: '80:85,22',
                        icmpType: null,
                        interface: null,
                        logLevel: null,
                        comment: null,
                        digest: null,
                    },
                ],
            },
        })
    )

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}/networking`)
    await page
        .locator('[data-slot=card]')
        .filter({ hasText: 'Port forwards' })
        .getByRole('button', { name: 'Add' })
        .click()

    const dialog = page.getByRole('dialog', { name: 'Add port forward' })
    const warning = dialog.getByText("The server's firewall blocks")
    await dialog.getByLabel('Server port').fill('3389')
    await expect(warning).toContainText('TCP 3389')
    await dialog.getByLabel('Server port').fill('22')
    await expect(warning).toHaveCount(0)
})

test.describe('backups', () => {
    const backup = {
        id: 1,
        uuid: '5f4b1c52-7f0e-4c0b-9d0e-000000000001',
        serverId: 1,
        storageId: 1,
        name: 'Before the upgrade',
        description: null,
        isLocked: false,
        trigger: 'manual',
        errorCode: null,
        errorMessage: null,
        fileName: 'backup/vzdump-qemu-100.vma.zst',
        size: GIB,
        progress: null,
        completedAt: '2026-12-20T10:05:00Z',
        createdAt: '2026-12-20T10:00:00Z',
    }

    test.beforeEach(({ page }) =>
        page.route(/\/api\/client\/v1\/servers\/[\w-]+\/backups(\?|$)/, route =>
            route.fulfill({
                json: {
                    data: [backup],
                    pagination: {
                        total: 1,
                        count: 1,
                        perPage: 20,
                        currentPage: 1,
                        totalPages: 1,
                    },
                    meta: { backup_count: 1, backup_size: GIB },
                },
            })
        )
    )

    test('restoring a running server shuts it down first', async ({ page }) => {
        let sent: Record<string, unknown> | undefined
        await mockState(page, () => ({ powerState: 'running' }))
        // The panel shuts it down itself, and starts it again afterwards.
        await page.route('**/backups/*/restore', route => {
            sent = route.request().postDataJSON()

            return route.fulfill({ status: 204 })
        })

        const server = await customerServer(page)
        await page.goto(`/servers/${server.uuidShort}/backups`)
        await page
            .getByRole('row', { name: /Before the upgrade/ })
            .getByRole('button')
            .last()
            .click()
        await page.getByRole('menuitem', { name: 'Restore' }).click()

        const question = page.getByRole('alertdialog')
        await expect(question).toContainText('password and SSH keys')
        await question
            .getByRole('button', { name: 'Shut down and restore' })
            .click()

        await expect
            .poll(() => sent)
            .toEqual({ confirm_guest: false, shut_down: true })
    })

    test('an administrator is shown whose VM is in a backup', async ({
        page,
    }) => {
        const sent: Record<string, unknown>[] = []
        await mockState(page, () => ({ powerState: 'stopped' }))
        await page.route('**/backups/*/restore', route => {
            const body = route.request().postDataJSON()
            sent.push(body)

            return body.confirm_guest
                ? route.fulfill({ status: 204 })
                : route.fulfill({
                      status: 409,
                      json: {
                          message: 'Convoy doesn’t know the VM in this backup.',
                          code: 'backup_not_recognized',
                          details: {
                              name: 'db-prod',
                              addresses: ['203.0.113.9'],
                              uuid: 'ffffffff-0000-4000-8000-000000000009',
                              serverUuid:
                                  '11111111-2222-4333-8444-555555555555',
                          },
                      },
                  })
        })

        const server = await customerServer(page)
        await page.goto(`/servers/${server.uuidShort}/backups`)
        await page
            .getByRole('row', { name: /Before the upgrade/ })
            .getByRole('button')
            .last()
            .click()
        await page.getByRole('menuitem', { name: 'Restore' }).click()

        const question = page.getByRole('alertdialog')
        await question.getByRole('button', { name: 'Restore' }).click()

        await expect(question).toContainText('Was this')
        await expect(question.getByRole('term')).toHaveText([
            'Name in the backup',
            'Address in the backup',
            'UUID in the backup',
            "This server's UUID",
        ])
        await expect(question).toContainText(
            'ffffffff-0000-4000-8000-000000000009'
        )
        await question.getByRole('button', { name: 'Restore' }).click()

        await expect
            .poll(() => sent.map(body => body.confirm_guest))
            .toEqual([false, true])
    })

    test('a limit lowered to 0 is explained', async ({ page }) => {
        await patchServer(page, () => ({
            limits: { backups: { count: 0, size: -1 } },
        }))
        await mockState(page, () => ({}))

        const server = await customerServer(page)
        await page.goto(`/servers/${server.uuidShort}/backups`)

        await expect(
            page.getByText("This server's backup limit is 0")
        ).toBeVisible()
        await expect(page.getByText('1 of 0')).toHaveCount(0)
    })

    test('a new backup has a name already', async ({ page }) => {
        await patchServer(page, () => ({
            limits: { backups: { count: 5, size: -1 } },
            hasBackupStorage: true,
        }))
        await mockState(page, () => ({}))

        const server = await customerServer(page)
        await page.goto(`/servers/${server.uuidShort}/backups`)
        await page.getByRole('button', { name: 'Create backup' }).click()

        await expect(
            page.getByRole('dialog').getByRole('textbox', { name: 'Name' })
        ).toHaveValue(/^Backup .*\d/)
    })
})

test('a permission brings the page it needs', async ({ page }) => {
    await mockState(page, () => ({}))
    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}/sharing`)
    await page.getByRole('button', { name: 'Share server' }).first().click()

    const dialog = page.getByRole('dialog', { name: 'Share server' })
    await expect(dialog.getByRole('checkbox')).toHaveCount(0)
    await dialog.getByRole('radio', { name: /Custom/ }).click()

    const list = dialog.getByRole('checkbox', { name: 'List backups' })
    await dialog.getByRole('checkbox', { name: 'Take backups' }).click()
    await expect(list).toBeChecked()
    await expect(list).toBeDisabled()

    // Free again once nothing needs it.
    await dialog.getByRole('checkbox', { name: 'Take backups' }).click()
    await expect(list).toBeEnabled()
})

test('an install has one progress, and an older one is not taken for it', async ({
    page,
}) => {
    let isRunning = false
    const step = (id: number, name: string, status: string, current = 0) => ({
        id,
        name,
        status,
        progressMode: current ? 'determinate' : 'indeterminate',
        sequence: id,
        progressCurrent: current,
        progressTotal: current ? 100 : 0,
        startedAt: null,
        completedAt: null,
        errorCode: null,
        errorReason: null,
        errorMessage: null,
    })

    await patchServer(page, () => ({ lifecycle: 'installing' }))
    await page.route('**/settings/image-groups', route =>
        route.fulfill({
            json: {
                data: [
                    {
                        uuid: 'group-1',
                        name: 'Debian',
                        definitions: [
                            { uuid: 'image-1', name: 'Debian 13 (Trixie)' },
                        ],
                    },
                ],
            },
        })
    )
    await page.route('**/api/client/v1/servers/*/deployment', route =>
        route.fulfill({
            json: {
                data: {
                    id: isRunning ? 2 : 1,
                    serverId: 1,
                    imageDefinitionId: null,
                    imageVersionId: null,
                    status: isRunning ? 'running' : 'completed',
                    type: 'reinstall',
                    shouldStartOnCompletion: true,
                    requestedAt: new Date().toISOString(),
                    completedAt: isRunning ? null : new Date().toISOString(),
                    image: { uuid: 'image-1', name: 'Debian 13 (Trixie)' },
                    steps: isRunning
                        ? [
                              step(1, 'fetch-image', 'completed'),
                              step(2, 'import', 'running', 50),
                              step(3, 'configure', 'pending'),
                              step(4, 'start-vm', 'pending'),
                          ]
                        : [step(1, 'start-vm', 'completed')],
                },
            },
        })
    )

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}`)
    await expect(page.getByText('Installing server')).toBeVisible()
    await page.waitForTimeout(1_000)
    await expect(page.getByText('All steps finished')).toHaveCount(0)

    isRunning = true
    // Its group is already in the name.
    await expect(
        page.getByText('Installing \u2068Debian 13 (Trixie)\u2069')
    ).toBeVisible()
    // One step of four and half of the next, not the step's own 50%.
    await expect(page.getByText('37%', { exact: true })).toBeVisible()
})

test('a server is shared at a level, and the list says which', async ({
    page,
}) => {
    await mockState(page, () => ({}))
    const person = (id: number, name: string, permissions: string[]) => ({
        uuid: `5f4b1c52-7f0e-4c0b-9d0e-00000000000${id}`,
        name,
        email: `${name.toLowerCase()}@e2e.test`,
        avatarUrl: null,
        isPending: false,
        permissions,
        createdAt: '2026-12-20T10:00:00Z',
    })
    const view = [
        'firewall.read',
        'backup.read',
        'activity.read',
        'statistics.read',
    ]
    let sent: { email: string; permissions: string[] } | undefined
    await page.route('**/api/client/v1/servers/*/subusers', route => {
        if (route.request().method() === 'POST') {
            sent = route.request().postDataJSON()

            return route.fulfill({ json: { data: person(3, 'Eve', view) } })
        }

        return route.fulfill({
            json: {
                data: [
                    person(1, 'Ada', view),
                    person(2, 'Bob', ['backup.read', 'backup.create']),
                    person(4, 'Cy', []),
                ],
            },
        })
    })

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}/sharing`)
    await expect(page.getByRole('row', { name: /Ada/ })).toContainText(
        'View only'
    )
    await expect(page.getByRole('row', { name: /Bob/ })).toContainText('Custom')
    await expect(page.getByRole('row', { name: /Cy/ })).toContainText(
        'No access yet'
    )

    await page.getByRole('button', { name: 'Share server' }).first().click()
    const dialog = page.getByRole('dialog', { name: 'Share server' })
    await dialog.getByRole('textbox', { name: 'Email' }).fill('eve@e2e.test')
    await dialog.getByRole('button', { name: 'Share' }).click()
    await expect(dialog.getByRole('alert')).toHaveText(
        'Choose what they can do'
    )

    await dialog.getByRole('radio', { name: /Power and console/ }).click()
    // Custom starts from there.
    await dialog.getByRole('radio', { name: /Custom/ }).click()
    await expect(
        dialog.getByRole('checkbox', { name: 'Open a console' })
    ).toBeChecked()
    await dialog.getByRole('radio', { name: /View only/ }).click()
    await expect(dialog.getByRole('checkbox')).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Share' }).click()

    await expect(page.getByText('Server shared')).toBeVisible()
    expect(sent?.email).toBe('eve@e2e.test')
    expect([...sent!.permissions].sort()).toEqual([...view].sort())
})

test('behind NAT, Overview lists where the forwards are reached', async ({
    page,
}) => {
    await mockState(page, () => ({}))
    const address = {
        id: 1,
        addressBlockId: 1,
        serverId: 1,
        state: 'assigned',
        stateReason: null,
        note: null,
        version: 'ipv4',
        ip: '10.30.10.2',
        prefixLength: 24,
        gateway: '10.30.10.1',
        macAddress: null,
        isPrimary: true,
    }
    const forward = (id: number, privatePort: number, more = {}) => ({
        id,
        protocol: 'tcp',
        publicPort: 30000 + id,
        privatePort,
        description: null,
        isRefused: false,
        refusedReason: null,
        ...more,
    })
    let publicAddress: string | null = '203.0.113.24'
    await page.route('**/api/client/v1/servers/*/addresses', route =>
        route.fulfill({ json: { data: [address] } })
    )
    await page.route('**/api/client/v1/servers/*/port-forwards', route =>
        route.fulfill({
            json: {
                data: {
                    unavailableReason: null,
                    rangeStart: 30000,
                    rangeEnd: 30199,
                    limit: null,
                    publicAddress,
                    privateAddress: '10.30.10.2',
                    forwards: [
                        forward(1, 25565, { description: 'Minecraft' }),
                        forward(2, 22),
                        forward(3, 80, { isRefused: true }),
                        forward(4, 80),
                    ],
                },
            },
        })
    )

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}`)
    const card = page
        .locator('[data-slot=card]')
        .filter({ hasText: 'Addresses' })
        .filter({ hasText: 'Gateway' })
        .last()
    const rows = card.locator('[data-slot=card-row]')
    await expect(rows).toHaveText([
        '203.0.113.24:30002SSH',
        /^203\.0\.113\.24:30001.*Minecraft/,
        '203.0.113.24:30004Port 80',
        '10.30.10.2Private',
        '10.30.10.1Gateway',
    ])
    await expect(
        rows.first().getByRole('button', { name: /SSH address/ })
    ).toBeVisible()

    // Without a public address there's nothing to connect to.
    publicAddress = null
    await page.reload()
    await expect(rows).toHaveText(['10.30.10.2Private', '10.30.10.1Gateway'])
})

test('a panel without images says so where the first one is chosen', async ({
    page,
}) => {
    await patchServer(page, () => ({ lifecycle: 'deferred_os_selection' }))
    await page.route('**/settings/image-groups', route =>
        route.fulfill({ json: { data: [] } })
    )

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}`)

    await expect(
        page.getByText("There's no operating system to install.")
    ).toBeVisible()
    await expect(page.getByText('Version', { exact: true })).toHaveCount(0)
})

test('a first install takes the SSH keys that are ticked', async ({ page }) => {
    const key = (id: number, name: string) => ({
        id,
        name,
        publicKey: `ssh-ed25519 AAAAkey${id} ${name}`,
        createdAt: '2026-12-20T10:00:00Z',
    })
    let sent: Record<string, unknown> | undefined
    await patchServer(page, () => ({ lifecycle: 'deferred_os_selection' }))
    await page.route('**/api/client/v1/account/ssh-keys', route =>
        route.fulfill({
            json: { data: [key(1, 'laptop'), key(2, 'desktop')] },
        })
    )
    await page.route('**/settings/image-groups', route =>
        route.fulfill({
            json: {
                data: [
                    {
                        uuid: 'group-1',
                        name: 'Debian',
                        definitions: [
                            {
                                uuid: 'image-1',
                                name: 'Debian 13 (Trixie)',
                                ostype: 'l26',
                                effectiveHardware: {},
                                provisionerFields: [],
                            },
                        ],
                    },
                ],
            },
        })
    )
    await page.route('**/settings/reinstall', route => {
        const request = route.request()

        if (request.method() === 'POST') sent = request.postDataJSON()

        return route.fulfill({
            status: request.method() === 'POST' ? 202 : 200,
            json: { data: { erasedDisks: [] } },
        })
    })

    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}`)
    await page.getByText('Debian', { exact: true }).click()
    await page.getByText('Debian 13 (Trixie)').click()

    const desktop = page.getByRole('checkbox', { name: 'desktop' })
    await expect(page.getByRole('checkbox', { name: 'laptop' })).toBeChecked()
    await expect(desktop).toBeChecked()
    await desktop.click()
    await expect(desktop).not.toBeChecked()
    // No password: a key is enough.
    await page.getByRole('button', { name: 'Install operating system' }).click()

    await expect
        .poll(() => sent?.ssh_keys)
        .toEqual(['ssh-ed25519 AAAAkey1 laptop'])
    // The page reads the server again, which the test's end would cut off.
    await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test.describe('on a phone', () => {
    const { defaultBrowserType: _, ...phone } = devices['iPhone SE']
    test.use({ ...phone, permissions: ['clipboard-read', 'clipboard-write'] })

    test('the address and the main buttons come before the graphs', async ({
        page,
    }) => {
        let command: string | null = null
        await mockState(page, () => ({
            pendingPowerAction: command
                ? { command, requestedAt: new Date().toISOString() }
                : null,
        }))
        await patchServer(page, () => ({ address: '203.0.113.24' }))
        await page.route('**/api/client/v1/servers/*/power', route => {
            command = route.request().postDataJSON().command

            return route.fulfill({ status: 204 })
        })

        const server = await customerServer(page)
        await page.goto(`/servers/${server.uuidShort}`)
        const main = page.getByRole('main')
        const buttons = ['Console', 'Restart', 'Shut down'].map(name =>
            main.getByRole('button', { name, exact: true })
        )
        for (const button of buttons) {
            await expect(button).toBeInViewport({ ratio: 1 })
        }
        const boxes = await Promise.all(buttons.map(b => b.boundingBox()))
        expect(new Set(boxes.map(box => Math.round(box!.width))).size).toBe(1)
        expect(boxes[0]!.height).toBeGreaterThanOrEqual(56)
        const usage = (await main
            .getByRole('heading', { name: 'Usage' })
            .boundingBox())!
        expect(usage.y).toBeGreaterThan(boxes[0]!.y + boxes[0]!.height)

        await main.getByRole('button', { name: 'Copy 203.0.113.24' }).tap()
        expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(
            '203.0.113.24'
        )

        await buttons[1]!.tap()
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Restart' })
            .tap()
        // Asked again at once, not at the next look two seconds later.
        await expect(
            main.getByText('Restarting').filter({ visible: true })
        ).toBeVisible({ timeout: 1_500 })

        await main.getByRole('button', { name: 'More actions' }).tap()
        await expect(
            page.getByRole('menuitem', { name: 'Force off' })
        ).toBeVisible()
        // The restart that waits can be forced, not asked for again.
        await expect(
            page.getByRole('menuitem', { name: 'Force restart' })
        ).toBeVisible()
        await expect(
            page.getByRole('menuitem', { name: 'Restart', exact: true })
        ).toHaveCount(0)
    })

    test('backups come before a schedule list with nothing in it', async ({
        page,
    }) => {
        await page.route(/\/backup-schedules$/, route =>
            route.request().method() === 'GET'
                ? route.fulfill({
                      json: {
                          data: [],
                          meta: {
                              limit: 3,
                              committed: 0,
                              canCompress: true,
                              canManage: true,
                          },
                      },
                  })
                : route.fallback()
        )
        await patchServer(page, () => ({
            limits: { backups: { count: 3, size: -1 } },
            hasBackupStorage: true,
        }))

        const server = await customerServer(page)
        await page.goto(`/servers/${server.uuidShort}/backups`)
        const main = page.getByRole('main')
        const backups = main.getByText('No backups')
        const schedules = main
            .getByText('No schedules')
            .filter({ visible: true })
        await expect(backups).toBeVisible()
        await expect(schedules).toHaveCount(1)
        expect((await schedules.boundingBox())!.y).toBeGreaterThan(
            (await backups.boundingBox())!.y
        )

        await main.getByRole('button', { name: 'New schedule' }).tap()
        await expect(
            page.getByRole('dialog', { name: 'New schedule' })
        ).toBeVisible()
    })
})

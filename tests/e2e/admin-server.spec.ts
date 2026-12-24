import { type Page, expect, test } from '@playwright/test'

import { getData, readJson } from './support/api'
import { LIMITS_SERVER, storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

// The page still asks for its data when a test ends.
test.afterEach(({ page }) => page.unrouteAll({ behavior: 'ignoreErrors' }))

/** Opens the seeded server's admin page with some fields of it changed. */
const openServer = async (page: Page, patch: Record<string, unknown>) => {
    await page.route(
        url => /\/api\/admin\/servers\/\d+$/.test(url.pathname),
        async route => {
            const response = await route.fetch()
            const body = await readJson(response)
            Object.assign(body.data, patch)
            await route.fulfill({ response, json: body })
        }
    )

    const [server] = await getData(
        page,
        `/api/admin/servers?filter[name]=${encodeURIComponent(LIMITS_SERVER)}`
    )
    if (!server) throw new Error(`No ${LIMITS_SERVER}; did the seeder run?`)

    await page.goto(`/admin/servers/${server.id}`)

    return server
}

test('a node that is down is named as the cause', async ({ page }) => {
    const server = await openServer(page, { isNodeUnreachable: true })

    await expect(
        page.getByText("This server's node can't be reached")
    ).toBeVisible()
    await expect(page.getByRole('link', { name: 'Open node' })).toHaveAttribute(
        'href',
        `/admin/nodes/${server.nodeId}`
    )

    const migrate = page.getByRole('button', { name: 'Migrate' })
    await expect(migrate).toHaveAttribute('aria-disabled', 'true')
    await migrate.hover()
    await expect(page.getByRole('tooltip')).toContainText("can't be reached")
})

test('a flag is explained above the graphs, with what to do', async ({
    page,
}) => {
    await openServer(page, {
        flaggedAt: new Date().toISOString(),
        flagReason: 'missing_bridge',
        flagProperties: { node: 'pve-2', bridge: 'vmbr1' },
    })

    const notice = page
        .getByRole('status')
        .filter({ hasText: 'which has no vmbr1' })
    await expect(notice).toBeVisible()
    await expect(
        notice.getByRole('link', { name: 'Open network' })
    ).toBeVisible()

    const specifications = page.getByText('Specifications', { exact: true })
    const above = await notice.boundingBox()
    const below = await specifications.boundingBox()
    expect(above!.y).toBeLessThan(below!.y)

    await expect(page.getByRole('button', { name: 'Migrate' })).toHaveAttribute(
        'aria-disabled',
        'true'
    )
})

test('a preset whose image was deleted says so', async ({ page }) => {
    await page.route('**/api/admin/server-presets*', route =>
        route.fulfill({
            json: {
                data: [
                    {
                        uuid: '5f4b1c52-7f0e-4c0b-9d0e-000000000002',
                        name: 'Small web server',
                        description: null,
                        settings: {
                            nodeId: null,
                            limits: {
                                cpu: 2,
                                memory: 2 * 1024 ** 3,
                                disk: 20 * 1024 ** 3,
                            },
                            imageGroupUuid: null,
                            imageUuid: '5f4b1c52-7f0e-4c0b-9d0e-000000000003',
                        },
                        createdAt: '2026-12-20T10:00:00Z',
                        updatedAt: '2026-12-20T10:00:00Z',
                    },
                ],
            },
        })
    )

    await page.goto('/admin/server-presets')
    await expect(
        page.getByRole('row', { name: /Small web server/ })
    ).toContainText('Image deleted')
})

test('an import without a node leads to adding one', async ({ page }) => {
    await page.route(
        url => url.pathname === '/api/admin/nodes',
        route =>
            route.fulfill({
                json: {
                    data: [],
                    pagination: {
                        total: 0,
                        count: 0,
                        perPage: 100,
                        currentPage: 1,
                        totalPages: 1,
                    },
                },
            })
    )

    await page.goto('/admin/servers/import')
    await expect(page.getByText('No nodes', { exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Add node' })).toHaveAttribute(
        'href',
        '/admin/nodes/create'
    )
})

/** The import page with one VM on it, and what the panel answers when that is read. */
const openImport = async (
    page: Page,
    answer: { status?: number; json: Record<string, unknown> }
) => {
    await page.route('**/api/admin/servers/import/guests', route =>
        route.fulfill({
            json: {
                data: {
                    guests: [
                        {
                            nodeId: 1,
                            nodeName: 'us-west',
                            vmid: 161,
                            name: 'shop',
                            status: 'running',
                            cpuCount: 2,
                            memory: 2 * 1024 ** 3,
                            diskSize: 20 * 1024 ** 3,
                            uptimeInSeconds: 7200,
                            blockReason: null,
                            blockProperties: null,
                        },
                    ],
                    unreachable: [],
                    containerCount: 0,
                },
            },
        })
    )
    await page.route('**/api/admin/servers/import/guests/1/161', route =>
        route.fulfill(answer)
    )
    await page.goto('/admin/servers/import?guest=1:161')
}

for (const { what, status, code, message, shown } of [
    {
        what: 'an error of the panel',
        status: 500,
        code: 'server_error',
        message: 'Server Error',
        shown: 'Try again. If the problem continues, check your connection.',
    },
    {
        what: 'a node that is away',
        status: 503,
        code: 'node_unreachable',
        message: "Convoy couldn't reach us-west.",
        shown: "Convoy couldn't reach us-west.",
    },
]) {
    test(`a VM that can't be read for an import: ${what}`, async ({ page }) => {
        await openImport(page, { status, json: { message, code } })

        const alert = page.getByRole('alert').filter({ hasText: 'shop' })
        await expect(alert).toContainText("Couldn't read shop")
        await expect(alert).toContainText(shown)
        await expect(alert.getByRole('button', { name: 'Retry' })).toBeVisible()
    })
}

test('the import says which server to delete after it', async ({ page }) => {
    await openImport(page, {
        json: {
            data: {
                nodeId: 1,
                nodeName: 'us-west',
                vmid: 161,
                name: 'shop',
                cpuCount: 2,
                memory: 2 * 1024 ** 3,
                digest: 'a',
                smbiosUuid: '5f4b1c52-7f0e-4c0b-9d0e-000000000161',
                previousServer: {
                    id: 9,
                    name: 'shop',
                    nodeName: 'us-east',
                    vmid: 160,
                },
                bridge: 'vmbr0',
                macAddress: 'BC:24:11:00:00:01',
                vlanTag: null,
                networkInterfaceId: 1,
                isInterfaceVlanAware: false,
                isVlanAwareSetInProxmox: false,
                pools: [{ id: 1, name: 'NAT' }],
                disks: [
                    {
                        interface: 'scsi0',
                        size: 20 * 1024 ** 3,
                        isBoot: true,
                        storageId: 1,
                        storageName: 'local-lvm',
                    },
                ],
                addresses: [
                    {
                        ip: '10.60.0.3',
                        prefixLength: 24,
                        version: 'ipv4',
                        gateway: '10.60.0.1',
                        verdict: 'mint',
                        block: { id: 1, name: '10.60.0.0/24' },
                        pool: { id: 1, name: 'NAT' },
                        addressId: null,
                        holder: null,
                        candidates: [],
                    },
                ],
                extraInterfaces: [],
                hasDormantFirewallRules: false,
                tags: [],
                blockReason: null,
                blockProperties: null,
            },
        },
    })

    const next = page.getByRole('button', { name: 'Continue' })
    await next.click()
    await page.getByRole('button', { name: 'Owner', exact: true }).click()
    await page.getByRole('option', { name: /E2E User/ }).click()
    await next.click()
    await next.click()

    await expect(
        page.getByText(
            /^This VM has the UUID of .*shop.*, which Convoy has on .*us-east.*, VMID 160\. Check that it's the current VM/
        )
    ).toBeVisible()
    await expect(page.getByText('10.60.0.0/24')).toBeVisible()
})

/** The server's page, after its last migration failed at one of its last steps. */
const openFailedMigration = async (
    page: Page,
    step: 'rebind-network' | 'start-vm',
    server: Record<string, unknown>
) => {
    const patch: Record<string, unknown> = {
        lifecycle: 'migration_failed',
        isNodeUnreachable: false,
        node: { id: 1, displayName: 'us-east-2' },
        ...server,
    }
    const calls: string[] = []

    await page.route('**/api/admin/servers/*/deployment', route =>
        route.fulfill({
            json: {
                data: {
                    id: 1,
                    serverId: 1,
                    status: 'failed',
                    type: 'migrate',
                    isResumable: true,
                    shouldStartOnCompletion: true,
                    requestedAt: '2026-12-24T09:00:00Z',
                    completedAt: '2026-12-24T10:00:00Z',
                    steps: [
                        {
                            id: 1,
                            name: step,
                            status: 'failed',
                            progressMode: 'indeterminate',
                            errorCode: 'node_unreachable',
                            errorReason: "The node didn't answer.",
                            errorMessage: 'cURL error 7: Connection refused',
                        },
                    ],
                },
            },
        })
    )
    await page.route('**/api/admin/servers/*/migration/failure', route => {
        calls.push('dismiss')
        patch.lifecycle = 'ready'

        return route.fulfill({ status: 204, body: '' })
    })
    await page.route('**/api/admin/servers/*/migration/resume', route => {
        calls.push('resume')

        return calls.length === 1
            ? route.fulfill({
                  status: 409,
                  json: { message: 'Something else is done to this server.' },
              })
            : route.fulfill({ status: 201, json: { data: null } })
    })
    await openServer(page, patch)

    return calls
}

test('a migration that failed on the new node can go on, also once dismissed', async ({
    page,
}) => {
    const calls = await openFailedMigration(page, 'rebind-network', {
        isNetworkPending: true,
    })
    const missing = page.getByText(
        /The server is on .*us-east-2.* now, but its VM still has the network settings of the node it came from\. It can't be started until/
    )
    const retry = page.getByRole('button', { name: 'Try again' })
    const dismiss = page.getByRole('button', { name: 'Dismiss' })

    // Besides the badge.
    await expect(
        page.getByRole('alert').getByText('Migration failed')
    ).toBeVisible()
    await expect(page.getByText("The node didn't answer.")).toBeVisible()
    await expect(missing).toHaveCount(1)
    await expect(retry).toHaveCount(1)

    await retry.click()
    await expect(
        page.getByText("Couldn't try the migration again")
    ).toBeVisible()
    await expect(
        page.getByText('Something else is done to this server.')
    ).toBeVisible()

    await dismiss.click()
    await expect(page.getByText('Migration failed')).toHaveCount(0)
    await expect(missing).toHaveCount(1)
    await expect(page.getByRole('button', { name: 'Migrate' })).toHaveAttribute(
        'aria-disabled',
        'true'
    )

    await retry.click()
    await expect.poll(() => calls).toEqual(['resume', 'dismiss', 'resume'])
    await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('a migration that failed at its end says what is missing', async ({
    page,
}) => {
    await openFailedMigration(page, 'start-vm', {})
    await expect(
        page.getByText(/The server is on .*us-east-2.* now\. It only has to be/)
    ).toBeVisible()
    await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Dismiss' })).toBeVisible()

    // Convoy has it on the old node, so there is nothing to go back to.
    await page.unrouteAll({ behavior: 'ignoreErrors' })
    await openFailedMigration(page, 'rebind-network', { isSwitchPending: true })
    await expect(
        page.getByText(/^The VM is on the new node already, but Convoy/)
    ).toBeVisible()
    await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Dismiss' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Migrate' })).toHaveAttribute(
        'aria-disabled',
        'true'
    )

    // Its only VM is on the other one.
    await page.getByRole('button', { name: 'More actions' }).click()
    await page.getByRole('menuitem', { name: 'Delete' }).click()
    await expect(
        page
            .getByRole('dialog')
            .getByText(/also deletes its VM on the node it was being moved to/)
    ).toBeVisible()
})

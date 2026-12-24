import { Page, expect, test } from '@playwright/test'

import { api, findUser, readJson } from './support/api'
import { giveImagesABuild } from './support/images'
import { BUILD_NODE, UPLOAD_IMAGE, storageState, users } from './support/users'

test.use({ storageState: storageState('superadmin') })

const owner = (page: Page) =>
    page.getByRole('button', { name: 'Owner', exact: true })

/** Holds every search of the Owner list back, as a slow connection would. */
const slowSearch = async (page: Page, delay: number) => {
    await page.route(
        url =>
            url.pathname === '/api/admin/users' &&
            !!url.searchParams.get('filter[*]'),
        async route => {
            await new Promise(resolve => setTimeout(resolve, delay))
            await route.continue()
        }
    )
}

test.describe('Owner', () => {
    // The rows of the previous search stayed pickable until the new ones were
    // in, so typing a name and pressing Enter gave the server to someone else.
    test('Enter pressed before the results are in waits for them', async ({
        page,
    }) => {
        await slowSearch(page, 600)
        await page.goto('/admin/servers/create')
        await owner(page).click()

        const list = page.getByRole('listbox')
        await expect(list.getByRole('option').first()).toBeVisible()
        await page.getByPlaceholder('Search users').fill(users.user)
        await page.keyboard.press('Enter')

        await expect(list.getByRole('option', { selected: true })).toHaveCount(
            0
        )
        await expect(owner(page)).toContainText('E2E User')
        await expect(list).toBeHidden()
    })

    test('several matches are shown, with the first one highlighted', async ({
        page,
    }) => {
        await slowSearch(page, 600)
        await page.goto('/admin/servers/create')
        await owner(page).click()
        await page.getByPlaceholder('Search users').fill('@e2e.test')
        await page.keyboard.press('Enter')

        const first = page
            .getByRole('listbox')
            .getByRole('option', { selected: true })
        await expect(first).toContainText('@e2e.test')
        await expect(owner(page)).toContainText('Select a user')

        const name = await first.innerText()
        await page.keyboard.press('Enter')
        await expect(owner(page)).toContainText(name.split('\n')[1]!)
    })

    test('a customer who has no account yet can be added on the way', async ({
        page,
    }) => {
        const email = `new-${Date.now()}@e2e.test`

        await page.goto('/admin/servers/create')
        await page.getByLabel('Server name').fill('web-1')
        await owner(page).click()
        await page.getByPlaceholder('Search users').fill(email)
        await page.getByRole('option', { name: `Create user ${email}` }).click()

        const dialog = page.getByRole('dialog', { name: 'Add user' })
        await expect(dialog.getByLabel('Email')).toHaveValue(email)
        await dialog.getByLabel('Name').fill('Ada Byron')
        await dialog
            .getByRole('textbox', { name: 'Password' })
            .fill(`long-enough-${email}`)
        await dialog.getByRole('button', { name: 'Add user' }).click()

        await expect(dialog).toBeHidden()
        await expect(owner(page)).toContainText('Ada Byron')
        await expect(page.getByLabel('Server name')).toHaveValue('web-1')

        const { id } = await findUser(page, email)
        expect((await api(page).delete(`/api/admin/users/${id}`)).ok()).toBe(
            true
        )
    })
})

test('Enter in the image search takes the only match', async ({ page }) => {
    await giveImagesABuild(page)
    await page.goto('/admin/servers')
    await page.getByRole('button', { name: 'New server' }).click()

    const image = page.getByRole('button', { name: 'Image', exact: true })
    await image.click()

    const search = page.getByRole('searchbox', { name: 'Search images' })
    await search.fill(UPLOAD_IMAGE)
    await expect(page.getByRole('option', { name: UPLOAD_IMAGE })).toBeVisible()
    await search.press('Enter')

    await expect(search).toBeHidden()
    await expect(image).toContainText(UPLOAD_IMAGE)
})

test('a node’s tags make way for its name', async ({ page }) => {
    await page.route(
        url => url.pathname === '/api/admin/nodes',
        async route => {
            const response = await route.fetch()
            const body = await readJson(response)
            const data = body.data.map((node: { displayName: string }) =>
                node.displayName === BUILD_NODE
                    ? {
                          ...node,
                          displayName: 'us-southeast-datacenter-2-rack-14-b',
                          tags: ['north-america', 'nvme-storage', 'epyc-9004'],
                      }
                    : node
            )

            await route.fulfill({ response, json: { ...body, data } })
        }
    )
    await page.setViewportSize({ width: 390, height: 844 })
    await page.goto('/admin/servers/create')
    await page.getByRole('button', { name: 'Node', exact: true }).click()

    const row = page.getByRole('option').filter({ hasText: 'rack-14-b' })
    const name = row.getByText('us-southeast-datacenter-2-rack-14-b')
    await expect(name).toBeVisible()
    // Neither cut short nor pushed out of the list.
    expect(
        await name.evaluate(
            element =>
                element.scrollHeight <= element.clientHeight + 1 &&
                element.scrollWidth <= element.clientWidth + 1
        )
    ).toBe(true)
    await expect(row.getByText(/^\+\d$/)).toBeVisible()
    const right = (await row.boundingBox())!
    expect(right.x + right.width).toBeLessThanOrEqual(390)
})

test('a node with addresses on several VLANs asks for one', async ({
    page,
}) => {
    const network = (vlanTag: number | null, freeIpv4Count: number) => ({
        networkInterfaceId: 1,
        networkInterfaceName: 'vmbr0',
        vlanTag,
        effectiveVlanTag: vlanTag,
        vlanName: vlanTag === 10 ? 'customers' : null,
        freeIpv4Count,
        freeIpv6Count: 0,
        hasEnough: freeIpv4Count > 0,
    })

    const nodes = await page.request.get('/api/admin/nodes')
    const placement = {
        nodeId: (await readJson(nodes)).data[0].id,
        storageId: null,
        network: null,
        networks: [network(null, 0), network(10, 198), network(20, 12)],
        problem: 'network_not_chosen',
        message: null,
    }
    await page.route(
        url => url.pathname === '/api/admin/servers/placement',
        route => route.fulfill({ json: { data: placement } })
    )

    await page.goto('/admin/servers')
    await page.getByRole('button', { name: 'New server' }).click()

    const dialog = page.getByRole('dialog', { name: 'New server' })
    const picker = dialog.getByRole('button', { name: /Choose a network/ })
    await expect(picker).toBeVisible()
    await dialog.getByRole('button', { name: 'Create server' }).click()
    await expect(
        dialog.getByRole('alert').filter({ hasText: 'Choose a network' })
    ).toBeVisible()

    await picker.click()
    // Nothing is free on the bridge itself.
    await expect(
        page.getByRole('option').filter({ hasText: 'vmbr0' })
    ).toHaveAttribute('aria-disabled', 'true')

    await page.getByRole('option').filter({ hasText: 'VLAN 10' }).click()
    await expect(dialog.getByText('VLAN 10 · 198 free')).toBeVisible()
    await expect(
        dialog.getByRole('alert').filter({ hasText: 'Choose a network' })
    ).toBeHidden()
})

/** Fills in the first step; the node's one storage picks itself. */
const fillOwnerStep = async (page: Page) => {
    await owner(page).click()
    await page.getByPlaceholder('Search users').fill(users.user)
    await page.getByRole('option', { name: users.user }).click()
    await page.getByLabel('Server name').fill('web-1')
    await page.getByRole('button', { name: 'Node', exact: true }).click()
    await page.getByPlaceholder('Search nodes').fill(BUILD_NODE)
    await page.getByRole('option').filter({ hasText: BUILD_NODE }).click()
    // The panel asks the node for its free space first, and nothing answers.
    await expect(page.getByLabel('Storage')).toContainText('E2E Storage', {
        timeout: 30_000,
    })
}

const next = (page: Page) =>
    page.getByRole('button', { name: 'Continue' }).click()

/** Everything up to Review, with the image left to the owner. */
const fillAllSteps = async (page: Page) => {
    await fillOwnerStep(page)
    await next(page)
    await expect(page.getByLabel('vCPU')).toBeVisible()
    await next(page)
    await page.getByLabel('Network interface').click()
    await page.getByRole('option').filter({ hasText: 'vmbr0' }).click()
    await next(page)
    await page.getByRole('button', { name: 'Image', exact: true }).click()
    await page.getByRole('button', { name: 'Owner chooses' }).click()
    await next(page)
    await expect(
        page.getByRole('button', { name: 'Create server' })
    ).toBeVisible()
}

test.describe('steps', () => {
    test.slow()

    test('Back in the browser goes to the previous step, and leaving asks', async ({
        page,
    }) => {
        await page.goto('/admin/servers')
        await page.goto('/admin/servers/create')
        await fillOwnerStep(page)
        await next(page)
        await expect(page.getByLabel('vCPU')).toBeVisible()

        await page.goBack()
        await expect(page.getByLabel('Server name')).toHaveValue('web-1')

        await page
            .getByRole('navigation')
            .getByRole('link', { name: 'Nodes' })
            .click()
        const question = page.getByRole('alertdialog', {
            name: 'Leave without saving?',
        })
        await question.getByRole('button', { name: 'Stay' }).click()
        await expect(page.getByLabel('Server name')).toHaveValue('web-1')

        await page.getByRole('link', { name: 'Cancel' }).click()
        await question.getByRole('button', { name: 'Leave' }).click()
        await expect(page).toHaveURL(/\/admin\/servers$/)
    })

    test('an untouched form is left without a question', async ({ page }) => {
        await page.goto('/admin/servers/create?step=review')
        // Nothing is filled in, so the address can't skip ahead.
        await expect(page.getByLabel('Server name')).toBeVisible()
        await page.getByRole('link', { name: 'Cancel' }).click()
        await expect(page).toHaveURL(/\/admin\/servers$/)
    })

    test('a refusal is shown above the button, and a created server leaves the page', async ({
        page,
    }) => {
        await page.goto('/admin/servers/create')
        await fillAllSteps(page)

        const reason = 'There is no VMID left in the range of this node.'
        let refuse = true
        await page.route('**/api/admin/servers', route =>
            route.request().method() !== 'POST'
                ? route.fallback()
                : route.fulfill(
                      refuse
                          ? {
                                status: 409,
                                json: { code: 'no_vmid', message: reason },
                            }
                          : {
                                status: 200,
                                json: { data: { id: 1, name: 'web-1' } },
                            }
                  )
        )

        // The page ignores a click that comes right after Review appears.
        await page.waitForTimeout(600)
        const create = page.getByRole('button', { name: 'Create server' })
        await create.click()
        await expect(page.getByRole('alert')).toContainText(reason)

        refuse = false
        await create.click()
        const created = page.getByRole('dialog', { name: 'web-1 is created' })
        await expect(created).toContainText(
            'The owner chooses the operating system.'
        )
        await created.getByRole('button', { name: 'Done' }).click()
        await expect(page).toHaveURL(/\/admin\/servers$/)
    })

    for (const width of [320, 390, 768, 834]) {
        test(`every button is whole at ${width}px`, async ({ page }) => {
            await page.setViewportSize({ width, height: 900 })
            await page.goto('/admin/servers/create')
            await fillOwnerStep(page)
            await next(page)
            await expect(page.getByLabel('vCPU')).toBeVisible()

            for (const button of [
                page.getByRole('button', { name: 'Back', exact: true }),
                page.getByRole('button', { name: 'Save as preset' }),
                // The browser's Back leaves on a phone.
                ...(width < 640
                    ? []
                    : [page.getByRole('link', { name: 'Cancel' })]),
                page.getByRole('button', { name: 'Continue' }),
            ]) {
                await expect(button).toBeInViewport({ ratio: 1 })
            }

            // Wide enough to read what's in it, also beside the sidebar.
            const field = (await page.getByLabel('vCPU').boundingBox())!
            expect(field.width).toBeGreaterThan(120)
        })
    }
})

/** The dialog filled in, with an image that signs in as root, up to Create server. */
const fillDialog = async (page: Page, name: string) => {
    await giveImagesABuild(page, { effectiveHardware: { ciuser: 'root' } })
    // The seeded nodes have no addresses to give away.
    const nodes = await page.request.get('/api/admin/nodes')
    const placement = {
        nodeId: (await readJson(nodes)).data[0].id,
        storageId: null,
        network: null,
        networks: [],
        problem: null,
        message: null,
    }
    await page.route(
        url => url.pathname === '/api/admin/servers/placement',
        route => route.fulfill({ json: { data: placement } })
    )
    await page.goto('/admin/servers')
    await page.getByRole('button', { name: 'New server' }).click()

    const dialog = page.getByRole('dialog', { name: 'New server' })
    await owner(page).click()
    await page.getByPlaceholder('Search users').fill(users.user)
    await page.getByRole('option', { name: users.user }).click()
    await dialog.getByLabel('Server name').fill(name)
    await dialog.getByRole('button', { name: 'Image', exact: true }).click()
    await page
        .getByRole('searchbox', { name: 'Search images' })
        .fill(UPLOAD_IMAGE)
    await page.getByRole('option', { name: UPLOAD_IMAGE }).click()

    return dialog
}

test.describe('a created server', () => {
    test.use({ permissions: ['clipboard-read', 'clipboard-write'] })

    test('shows how to sign in, and the next one keeps the rest', async ({
        page,
    }) => {
        const sent: Record<string, unknown>[] = []
        await page.route('**/api/admin/servers', route => {
            if (route.request().method() !== 'POST') return route.fallback()

            sent.push(route.request().postDataJSON())

            return route.fulfill({
                json: {
                    data: { id: 1, name: 'web-1', address: '203.0.113.57' },
                },
            })
        })

        const dialog = await fillDialog(page, 'web-1')
        await dialog.getByRole('button', { name: 'Generate' }).click()
        const password = await dialog
            .getByRole('textbox', { name: 'Password' })
            .inputValue()
        await dialog.getByLabel('SSH key').fill('ssh-ed25519 AAAA web')
        await dialog.getByRole('button', { name: 'Create server' }).click()

        const created = page.getByRole('dialog', {
            name: 'web-1 is installing',
        })
        await expect(created).toContainText('203.0.113.57')
        await expect(created).not.toContainText(password)
        // It's nowhere else, so a press beside the dialog doesn't lose it.
        await page.mouse.click(5, 5)
        await created.getByRole('button', { name: 'Show password' }).click()
        await expect(created).toContainText(password)
        await created.getByRole('button', { name: 'Copy', exact: true }).click()
        expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(
            `Address: 203.0.113.57\nUser: root\nPassword: ${password}`
        )
        expect(sent[0]).toMatchObject({
            account_password: password,
            ssh_keys: ['ssh-ed25519 AAAA web'],
        })

        await created.getByRole('button', { name: 'Create another' }).click()
        await expect(dialog.getByLabel('Server name')).toHaveValue('')
        await expect(
            dialog.getByRole('textbox', { name: 'Password' })
        ).toHaveValue('')
        await expect(dialog.getByLabel('SSH key')).toHaveValue('')
        await expect(
            dialog.getByRole('button', { name: 'Image', exact: true })
        ).toContainText(UPLOAD_IMAGE)
    })

    test('keeps its login details when it is the first one on the list', async ({
        page,
    }) => {
        let isCreated = false
        await page.route(
            url => url.pathname === '/api/admin/servers',
            async route => {
                if (route.request().method() === 'POST') {
                    isCreated = true

                    return route.fulfill({
                        json: {
                            data: {
                                id: 1,
                                name: 'web-1',
                                address: '203.0.113.57',
                            },
                        },
                    })
                }

                const response = await route.fetch()
                const body = await readJson(response)

                return route.fulfill({
                    response,
                    json: isCreated
                        ? body
                        : {
                              ...body,
                              data: [],
                              pagination: { ...body.pagination, total: 0 },
                          },
                })
            }
        )

        const dialog = await fillDialog(page, 'web-1')
        await expect(page.getByText('No servers')).toBeAttached()
        await dialog.getByRole('button', { name: 'Generate' }).click()
        const refreshed = page.waitForResponse(
            response =>
                new URL(response.url()).pathname === '/api/admin/servers' &&
                response.request().method() === 'GET' &&
                isCreated
        )
        await dialog.getByRole('button', { name: 'Create server' }).click()

        const created = page.getByRole('dialog', {
            name: 'web-1 is installing',
        })
        await expect(created).toBeVisible()
        await refreshed
        await expect(page.getByText('No servers')).toHaveCount(0)
        await expect(created).toBeVisible()
        await expect(created).toContainText('203.0.113.57')
    })

    test('needs no password with an SSH key', async ({ page }) => {
        await page.route('**/api/admin/servers', route =>
            route.request().method() !== 'POST'
                ? route.fallback()
                : route.fulfill({
                      json: { data: { id: 1, name: 'web-1', address: null } },
                  })
        )

        const dialog = await fillDialog(page, 'web-1')
        await dialog.getByRole('button', { name: 'Create server' }).click()
        await expect(
            dialog.getByRole('textbox', { name: 'Password' })
        ).toHaveAttribute('aria-invalid', 'true')

        await dialog.getByLabel('SSH key').fill('ssh-ed25519 AAAA web')
        await dialog.getByRole('button', { name: 'Create server' }).click()
        await expect(
            page.getByRole('dialog', { name: 'web-1 is installing' })
        ).toContainText('You sign in with the SSH key.')
    })
})

test('a preset can be duplicated', async ({ page }) => {
    await page.goto('/admin/server-presets')
    const name = `E2E preset ${Date.now()}`
    const response = await api(page).post('/api/admin/server-presets', {
        name,
        settings: {
            limits: { cpu: 3, memory: 3 * 1024 ** 3, disk: 30 * 1024 ** 3 },
        },
    })
    expect(response.ok(), await response.text()).toBe(true)
    const { uuid } = (await readJson(response)).data
    await page.reload()

    await page.getByRole('button', { name: `Actions for ${name}` }).click()
    await page.getByRole('menuitem', { name: 'Duplicate' }).click()
    await expect(page.getByLabel('Name', { exact: true })).toHaveValue(
        `Copy of ${name}`
    )
    await expect(page.getByLabel('vCPU')).toHaveValue('3')
    await expect(page.locator('input[name=memory]')).toHaveValue('3')
    await expect(page.locator('input[name=disk]')).toHaveValue('30')

    await api(page).delete(`/api/admin/server-presets/${uuid}`)
})

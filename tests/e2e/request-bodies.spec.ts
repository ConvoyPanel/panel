import { Page, expect, test } from '@playwright/test'

import { api, findServer, findUser, getData } from './support/api'
import { BUILD_NODE, LIMITS_SERVER, storageState, users } from './support/users'

/*
 * What these pages send, by the names the API takes. The panel's own session is
 * only refused for a field that is missing, so a wrong name can go unnoticed.
 */

test.use({ storageState: storageState('superadmin') })

const e2eNode = async (page: Page) =>
    (
        await getData<{ id: number; displayName: string }[]>(
            page,
            '/api/admin/nodes?per_page=100'
        )
    ).find(node => node.displayName === BUILD_NODE)!

test('a firewall rule is added and turned off', async ({ page }) => {
    const { uuid } = await findServer(page, LIMITS_SERVER)
    const sent: Record<string, unknown>[] = []
    await page.route(`**/api/client/v1/servers/${uuid}/firewall/**`, route => {
        const request = route.request()
        if (request.method() !== 'GET') {
            sent.push(request.postDataJSON())

            return route.fulfill({ status: 204 })
        }

        const path = new URL(request.url()).pathname.split('/firewall/')[1]!
        const data = {
            rules: sent.slice(0, 1).map(rule => ({
                ...rule,
                position: 0,
                digest: 'abc',
            })),
            options: {
                is_enabled: true,
                has_ip_filter: false,
                inbound_policy: 'DROP',
                outbound_policy: 'ACCEPT',
                inbound_log_level: 'nolog',
                outbound_log_level: 'nolog',
                digest: 'abc',
                is_enforced: true,
            },
        }[path]

        return route.fulfill({ json: { data: data ?? [] } })
    })
    await page.goto(`/servers/${uuid}/firewall`)

    await page.getByRole('button', { name: 'Add rule' }).first().click()
    const dialog = page.getByRole('dialog', { name: 'New inbound rule' })
    await dialog.getByLabel('Comment').fill('web')
    await dialog.getByRole('button', { name: 'Add rule' }).click()
    await expect(dialog).toBeHidden()
    expect(sent[0]).toMatchObject({
        direction: 'in',
        action: 'ACCEPT',
        is_enabled: true,
        comment: 'web',
    })

    await page
        .getByRole('row')
        .filter({ hasText: 'web' })
        .getByRole('switch')
        .click()
    await expect.poll(() => sent.length).toBe(2)
    expect(sent[1]).toMatchObject({ is_enabled: false, comment: 'web' })
})

test('single sign-on sends the label of its button', async ({ page }) => {
    let sent: { providers: Record<string, unknown> } | undefined
    await page.route('**/api/admin/settings/oauth', async route => {
        if (route.request().method() === 'GET') return route.fallback()
        sent = route.request().postDataJSON()

        return route.fulfill({
            json: await (
                await api(page).get('/api/admin/settings/oauth')
            ).json(),
        })
    })
    await page.goto('/admin/settings/sign-in')

    // The names of the providers come from the answer.
    await expect(page.getByText('Users can sign in with GitHub.')).toBeVisible()
    await page
        .getByRole('switch', { name: 'Show on the sign-in page' })
        .last()
        .click()
    await page.getByLabel('Button label').fill('Example SSO')
    await page.getByLabel('Client ID').fill('convoy')
    await page.getByRole('button', { name: 'Save changes' }).click()

    await expect(
        page.getByText('Single sign-on settings updated')
    ).toBeVisible()
    expect(sent?.providers.oidc).toEqual({
        enabled: true,
        client_id: 'convoy',
        trust_email: false,
        label: 'Example SSO',
    })
})

test("a node's own panel address is shown and saved", async ({ page }) => {
    const { id } = await e2eNode(page)
    const sent: unknown[] = []
    let address: string | null = 'https://panel.e2e.example'
    // The real answer waits for the node, which doesn't give one.
    await page.route(`**/api/admin/nodes/${id}/connectivity`, route => {
        if (route.request().method() !== 'GET') {
            const body = route.request().postDataJSON()
            sent.push(body)
            address = body.agent_panel_url_override
        }

        return route.fulfill({
            json: {
                data: {
                    has_agent: true,
                    rows: [
                        {
                            path: 'agent_to_panel',
                            state: 'ok',
                            address: address ?? 'https://panel.example',
                            overridden: address !== null,
                            unverified: false,
                            detail: null,
                            reason: null,
                            command: null,
                            can_retry: false,
                        },
                    ],
                    relay_id: null,
                    relay_name: null,
                    relay_is_default: true,
                    agent_public_url: null,
                    agent_panel_url_override: address,
                },
            },
        })
    })
    await page.goto(`/admin/nodes/${id}`)

    const change = async (from: string, to: string) => {
        await page.getByRole('button', { name: 'Change', exact: true }).click()
        const dialog = page.getByRole('dialog', { name: 'Panel address' })
        await expect(dialog.getByLabel('URL')).toHaveValue(from)
        await dialog.getByLabel('URL').fill(to)
        await dialog.getByRole('button', { name: 'Save' }).click()
        await expect(dialog).toBeHidden()
    }
    await change('https://panel.e2e.example', '')
    await change('', 'https://panel2.e2e.example')
    expect(sent).toEqual([
        { agent_panel_url_override: null },
        { agent_panel_url_override: 'https://panel2.e2e.example' },
    ])
})

test('a link to an ISO is checked', async ({ page }) => {
    const link = 'https://mirror.e2e.example/debian-13.iso'
    let sent: unknown
    await page.route('**/api/admin/isos/query-remote-file', route => {
        sent = route.request().postDataJSON()

        return route.fulfill({
            json: {
                data: {
                    file_name: 'debian-13.iso',
                    size: 700 * 1024 ** 2,
                    mime_type: 'application/octet-stream',
                },
            },
        })
    })
    await page.goto('/admin/isos')
    await page.getByRole('button', { name: 'Add ISO' }).first().click()
    await page.getByLabel('Link', { exact: true }).fill(link)
    await page.getByLabel('Link', { exact: true }).blur()

    await expect(page.getByLabel('File name')).toHaveValue('debian-13.iso')
    expect(sent).toEqual({ url: link })
})

for (const [what, answer, shown] of [
    [
        'the reason the panel has',
        {
            message: 'mirror.e2e.example is a private address.',
            errors: { url: ['mirror.e2e.example is a private address.'] },
        },
        'mirror.e2e.example is a private address.',
    ],
    [
        'that no node could reach it',
        {
            message: 'The ISO link provided is either unreachable or invalid.',
            code: 'invalid_iso_link',
        },
        'None of your nodes could check this link. Enter the file name yourself.',
    ],
] as const) {
    test(`a link to an ISO that can't be checked says ${what}`, async ({
        page,
    }) => {
        await page.route('**/api/admin/isos/query-remote-file', route =>
            route.fulfill({ status: 422, json: answer })
        )
        await page.goto('/admin/isos')
        await page.getByRole('button', { name: 'Add ISO' }).first().click()
        const link = page.getByLabel('Link', { exact: true })
        await link.fill('https://mirror.e2e.example/debian-13.iso')
        await link.blur()

        await expect(
            page.getByRole('dialog').getByText(shown, { exact: true })
        ).toBeVisible()
    })
}

test('lists about one record name it in their filters', async ({ page }) => {
    const queries: URLSearchParams[] = []
    page.on('response', response => {
        if (
            /\/(audit-logs|firewall-policies|backup-policies)\?/.test(
                response.url()
            )
        ) {
            expect(response.status(), response.url()).toBe(200)
            queries.push(new URL(response.url()).searchParams)
        }
    })
    const last = (filter: string) =>
        expect.poll(() => queries.at(-1)?.get(`filter[${filter}]`))

    const user = await findUser(page, users.user)
    await page.goto(`/admin/users/${user.id}/activity?view=to`)
    await last('subject_type').toBe('user')

    const server = await findServer(page, LIMITS_SERVER)
    await page.goto(`/admin/servers/${server.id}/activity`)
    await last('subject_type').toBe('server')

    const node = await e2eNode(page)
    await page.goto(`/admin/nodes/${node.id}/policies/firewall`)
    await last('node_id').toBe(String(node.id))
    await page.goto(`/admin/nodes/${node.id}/policies/backups`)
    await last('node_id').toBe(String(node.id))
})

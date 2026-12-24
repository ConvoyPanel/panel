import { type Page, expect, test } from '@playwright/test'

import { findServer, findUser, getData } from './support/api'
import { signIn } from './support/auth'
import { BUILD_NODE, LIMITS_SERVER, storageState, users } from './support/users'

type Role = 'support' | 'billing' | 'network'

const NO_ACCESS = 'Your role doesn’t include this page'

/** Everything a page can offer that changes something. */
const CHANGES =
    /^(Add|New|Create|Save|Edit|Delete|Remove|Migrate|Suspend|Unsuspend|Import|Upload|Assign|Reserve|Generate|Attach|Stop new|Block|Enroll|Test|Move)\b/

/** What each role may change, by the page's path. */
const ALLOWED: Record<Role, RegExp | null> = {
    support: null,
    billing: /^\/admin\/users/,
    network: /^\/admin\/(nodes|ipam|storage)/,
}

/** What each role may not open at all. */
const CLOSED: Record<Role, RegExp> = {
    support:
        /\/(create|import)$|\/(relays|tokens|webhooks)$|^\/admin\/settings\//,
    billing:
        /\/(create|import)$|^\/admin\/(nodes|relays|ipam|storage|images|provisioners|isos|tokens|webhooks|settings)/,
    network:
        /^\/admin\/(servers|images|provisioners|isos|server-presets|policies|users|roles|tokens|webhooks|audit-log|settings)|^\/admin\/nodes\/(create$|\d+\/(servers|policies))/,
}

const paths = async (page: Page) => {
    const [server, user, nodes] = await Promise.all([
        findServer(page, LIMITS_SERVER),
        findUser(page, users.user),
        getData<{ id: number; displayName: string }[]>(
            page,
            '/api/admin/nodes?per_page=100'
        ),
    ])
    const node = nodes.find(({ displayName }) => displayName === BUILD_NODE)!

    return [
        '',
        '/nodes',
        '/nodes/create',
        ...[
            '',
            '/servers',
            '/storages',
            '/network',
            '/ipam',
            '/policies/backups',
            '/policies/firewall',
            '/settings',
        ].map(tab => `/nodes/${node.id}${tab}`),
        '/relays',
        '/servers',
        '/servers/create',
        '/servers/import',
        ...['', '/activity', '/disks', '/settings', '/addresses'].map(
            tab => `/servers/${server.id}${tab}`
        ),
        '/ipam',
        '/storage',
        '/images',
        '/provisioners',
        '/isos',
        '/server-presets',
        '/policies/backups',
        '/policies/firewall',
        '/users',
        ...['', '/servers', '/security', '/api-keys', '/activity'].map(
            tab => `/users/${user.id}${tab}`
        ),
        '/roles',
        '/tokens',
        '/webhooks',
        '/audit-log',
        '/settings/account',
        '/settings/mail',
    ].map(path => `/admin${path}`)
}

const consumer = (name: string, detail: string) => ({
    id: 1,
    route_key: '00000000-0000-4000-8000-000000000001',
    node_id: 1,
    name,
    size: 2 ** 30,
    owner: null,
    detail,
    deletable: true,
})

for (const role of ['support', 'billing', 'network'] as const) {
    test(`${role} opens every admin page without a refusal`, async ({
        page,
        browser,
    }) => {
        test.setTimeout(240_000)

        const admin = await browser.newPage({
            storageState: storageState('superadmin'),
        })
        const pages = await paths(admin)
        await admin.close()

        await signIn(page, role)

        const refused: string[] = []
        page.on('response', response => {
            if (response.status() === 403) {
                refused.push(
                    `${new URL(page.url()).pathname}: ${new URL(response.url()).pathname}`
                )
            }
        })

        const main = page.getByRole('main')

        for (const path of pages) {
            await page.goto(path)
            await expect(main).toBeVisible()

            if (CLOSED[role].test(path)) {
                await expect(main, path).toContainText(NO_ACCESS)
                await expect(page.locator('[data-page-line]')).toHaveCount(0)
                continue
            }

            // Nothing left to come, or a late answer goes unseen.
            await page.waitForLoadState('networkidle')
            await expect.soft(main, path).not.toContainText(NO_ACCESS)
            await expect
                .soft(main, path)
                .not.toContainText(
                    /check your connection|status code|don't have access|Something went wrong/i
                )

            if (ALLOWED[role]?.test(path)) continue

            const offered = await main
                .getByRole('button')
                .or(main.getByRole('link'))
                .evaluateAll(elements =>
                    elements
                        .filter(element => element.checkVisibility())
                        .map(
                            element =>
                                element.getAttribute('aria-label') ??
                                (element as HTMLElement).innerText
                        )
                )

            expect
                .soft(
                    offered.filter(name => CHANGES.test(name)),
                    path
                )
                .toEqual([])
        }

        expect(refused).toEqual([])
    })
}

test('only a role that manages servers can delete what fills a storage', async ({
    page,
    browser,
}) => {
    const admin = await browser.newPage({
        storageState: storageState('superadmin'),
    })
    const [storage] = await getData<{ id: number }[]>(
        admin,
        '/api/admin/storages'
    )
    await signIn(page, 'network')

    for (const [tab, actions] of [
        [admin, 2],
        [page, 0],
    ] as const) {
        await tab.route(
            `**/api/admin/storages/${storage.id}/consumers`,
            route =>
                route.fulfill({
                    json: {
                        data: {
                            servers: [consumer('E2E Web', 'vmid 104')],
                            backups: [consumer('E2E Nightly', '2 days ago')],
                            restorable_backups: 1,
                            restorable_backup_servers: 1,
                        },
                    },
                })
        )
        await tab.goto(`/admin/storage/${storage.id}`)

        const main = tab.getByRole('main')
        await expect(main.getByText('E2E Web')).toBeVisible()
        await expect(main.getByText('E2E Nightly')).toBeVisible()
        await expect(
            main.getByRole('button', { name: /^(Actions for|Open menu)/ })
        ).toHaveCount(actions)
    }

    await admin.close()
})

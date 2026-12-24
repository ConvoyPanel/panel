import { expect, test } from '@playwright/test'

import { api, getData, readJson } from './support/api'
import { storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

test('an address a move holds counts as reserved', async ({ page }) => {
    const response = await api(page).post('/api/admin/address-block-groups', {
        name: 'E2E Map',
        cidr: '10.213.0.0/29',
        node_ids: [],
    })
    const pool = (await readJson(response)).data
    const url = `/api/admin/address-block-groups/${pool.id}`

    try {
        const [block] = await getData<{ id: number }[]>(
            page,
            `${url}/address-blocks`
        )
        await page.route(
            `**${url}/address-blocks/${block!.id}/addresses/map*`,
            route =>
                route.fulfill({
                    json: {
                        data: {
                            window: null,
                            next_free: '10.213.0.4',
                            match: null,
                            units: [
                                'assigned',
                                'reserved',
                                'migrating',
                                'available',
                            ].map((state, index) => ({
                                state,
                                ip: `10.213.0.${index + 1}`,
                                address_id: null,
                                server_name: null,
                                note: null,
                            })),
                        },
                    },
                })
        )
        await page.goto(`/admin/ipam/${pool.id}/blocks/${block!.id}`)

        const main = page.getByRole('main')
        await expect(
            main.getByRole('button', { name: 'Reserved 2', exact: true })
        ).toBeVisible()
        await expect(
            main.getByRole('button', { name: 'Assigned 1', exact: true })
        ).toBeVisible()
    } finally {
        await page.unrouteAll({ behavior: 'ignoreErrors' })
        await api(page).delete(url)
    }
})

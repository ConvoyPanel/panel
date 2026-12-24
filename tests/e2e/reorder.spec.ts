import { Locator, Page, expect, test } from '@playwright/test'

import { findServer } from './support/api'
import { dragFinger, phone } from './support/touch'
import { LIMITS_SERVER, storageState } from './support/users'

test.use({ storageState: storageState('superadmin'), ...phone })

const rule = (position: number, comment: string) => ({
    position,
    direction: 'in',
    action: 'ACCEPT',
    isEnabled: true,
    macro: null,
    protocol: 'tcp',
    sourceAddress: null,
    destinationAddress: null,
    sourcePort: null,
    destinationPort: String(8000 + position),
    icmpType: null,
    interface: null,
    logLevel: null,
    comment,
    digest: 'abc',
})

const device = (name: string) => ({
    interface: name,
    media: 'disk',
    volume: `local:${name}`,
    mediaName: null,
    isCloudinitDrive: false,
    size: 1024 ** 3,
    format: 'raw',
    isEmulatingSsd: false,
    isIncludedInBackup: true,
    isReadonly: false,
    discardMode: null,
    isIoThreadEnabled: false,
})

/** The firewall as Proxmox would hold it; the seeded node has nothing behind it. */
const stubFirewall = async (page: Page, uuid: string) => {
    let rules = ['first', 'second', 'third'].map((name, i) => rule(i, name))

    await page.route(`**/api/client/v1/servers/${uuid}/firewall/**`, route => {
        const { pathname } = new URL(route.request().url())
        const path = pathname.split('/firewall/')[1]!

        if (path.endsWith('/move')) {
            const { position } = route.request().postDataJSON()
            const from = Number(path.split('/')[1])
            const [moved] = rules.splice(from, 1)
            rules.splice(position, 0, moved!)
            rules = rules.map((item, i) => ({ ...item, position: i }))

            return route.fulfill({ status: 204 })
        }

        const data = {
            rules,
            options: {
                isEnabled: true,
                hasIpFilter: false,
                inboundPolicy: 'DROP',
                outboundPolicy: 'ACCEPT',
                inboundLogLevel: 'nolog',
                outboundLogLevel: 'nolog',
                digest: 'abc',
                isEnforced: true,
            },
        }[path]

        return route.fulfill({ json: { data: data ?? [] } })
    })
}

/** Drags one row's grip past the middle of another's. */
const drag = async (page: Page, from: Locator, to: Locator) => {
    const start = (await from.boundingBox())!
    const end = (await to.boundingBox())!
    const x = start.x + start.width / 2

    await dragFinger(
        page,
        { x, y: start.y + start.height / 2 },
        { x, y: end.y + end.height / 2 + Math.sign(end.y - start.y) * 4 }
    )
}

const order = (page: Page, names: RegExp) =>
    page
        .getByRole('row')
        .filter({ hasText: names })
        .evaluateAll((rows, source) => {
            const pattern = new RegExp(source)

            return rows.map(row => row.textContent!.match(pattern)![0])
        }, names.source)

// The page scrolled instead: the browser took the drag after a few pixels, and
// deleting the rules and adding them again was the only way to reorder them.
test('firewall rules move under a finger, and from their menu', async ({
    page,
}) => {
    const { uuid } = await findServer(page, LIMITS_SERVER)
    await stubFirewall(page, uuid)
    await page.goto(`/servers/${uuid}/firewall`)

    const names = /first|second|third/
    const grip = (n: number) =>
        page.getByRole('button', { name: `Reorder rule ${n}` })
    await expect(grip(3)).toBeVisible()
    await grip(1).scrollIntoViewIfNeeded()

    await drag(page, grip(3), grip(1))
    await expect
        .poll(() => order(page, names))
        .toEqual(['third', 'first', 'second'])

    const menu = page.getByRole('button', { name: 'Actions for rule 1' })
    await expect(menu).toBeEnabled()
    await menu.click()
    await expect(page.getByRole('menuitem', { name: 'Move up' })).toBeDisabled()
    await page.getByRole('menuitem', { name: 'Move down' }).click()
    await expect
        .poll(() => order(page, names))
        .toEqual(['first', 'third', 'second'])
})

test('the boot order changes under a finger, and from the menu', async ({
    page,
}) => {
    const { uuid } = await findServer(page, LIMITS_SERVER)
    let names = ['scsi0', 'scsi1', 'scsi2']
    const devices = names.map(device)
    await page.route(`**/api/client/v1/servers/${uuid}/**`, route => {
        const { pathname } = new URL(route.request().url())

        if (pathname.endsWith('/boot-order')) {
            names = route.request().postDataJSON().boot_order

            return route.fulfill({ status: 204 })
        }

        return pathname.endsWith('/storage')
            ? route.fulfill({ json: { data: { devices, bootOrder: names } } })
            : route.fallback()
    })
    await page.goto(`/servers/${uuid}/storage`)

    // The buttons are named after what a device is, and these are alike.
    const row = (name: string) =>
        page.getByRole('row').filter({ hasText: name })
    const grip = (name: string) =>
        row(name).getByRole('button', { name: /^Reorder/ })
    await grip('scsi0').scrollIntoViewIfNeeded()

    await drag(page, grip('scsi0'), grip('scsi1'))
    await expect
        .poll(() => order(page, /scsi\d/))
        .toEqual(['scsi1', 'scsi0', 'scsi2'])

    await row('scsi2')
        .getByRole('button', { name: /^Actions for/ })
        .click()
    await page.getByRole('menuitem', { name: 'Move up' }).click()
    await expect
        .poll(() => order(page, /scsi\d/))
        .toEqual(['scsi1', 'scsi2', 'scsi0'])

    await page.getByRole('button', { name: 'Save changes' }).click()
    await expect(page.getByText('Boot order updated')).toBeVisible()
    expect(names).toEqual(['scsi1', 'scsi2', 'scsi0'])
})

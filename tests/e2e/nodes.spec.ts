import { expect, test } from '@playwright/test'

import { api, getData } from './support/api'
import { storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

test('a tag that an ended key refuses is sent once, and a new command takes it', async ({
    page,
}) => {
    const saves: string[] = []
    const ended =
        'This enrollment key has been used up, revoked or has expired.'
    await page.route('**/api/admin/anchors/enrollment-keys/*', route => {
        if (route.request().method() !== 'PATCH') return route.fallback()

        saves.push(route.request().postData() ?? '')

        return route.fulfill({ status: 409, json: { message: ended } })
    })

    await page.goto('/admin/nodes/create')
    await expect(page.getByText('Waiting for the node')).toBeVisible()

    await page.getByLabel('Tags', { exact: true }).fill('fra,')
    await expect(page.getByText('the command has ended')).toBeVisible()
    // The field used to send the tag again as soon as it was refused.
    await page.waitForTimeout(1_000)
    expect(saves).toHaveLength(1)

    const created = page.waitForRequest(
        request =>
            request.method() === 'POST' &&
            request.url().endsWith('/api/admin/anchors/enrollment-keys')
    )
    await page.getByRole('button', { name: 'New command' }).click()
    expect((await created).postDataJSON().tags).toEqual(['fra'])
    await expect(page.getByText('the command has ended')).toHaveCount(0)
})

test('a pasted list of tags is split, and what is still being typed is saved too', async ({
    page,
}) => {
    await page.goto('/admin/server-presets/create')
    await page.getByRole('button', { name: 'Tagged nodes' }).click()

    const field = page.getByLabel('Tags', { exact: true })
    await field.fill('fra,nvme amd')
    await expect(page.getByRole('button', { name: 'Remove fra' })).toBeVisible()
    await expect(
        page.getByRole('button', { name: 'Remove nvme' })
    ).toBeVisible()
    await expect(field).toHaveValue('amd')

    await field.press('Enter')
    await expect(page.getByRole('button', { name: 'Remove amd' })).toBeVisible()
    await expect(field).toHaveValue('')
})

test('the dashboard says when it could not check for updates', async ({
    page,
}) => {
    await page.route('**/api/admin/overview/update-notices', route =>
        route.fulfill({ status: 500, json: { message: 'Server Error' } })
    )

    await page.goto('/admin')
    const failed = page.getByText('Couldn’t check for updates').first()
    const showAll = page.getByRole('button', { name: 'Show all' })

    // The request is tried again a few times first, and the card shows four
    // rows, which a panel in use can fill with others.
    await expect(async () => {
        if (await showAll.isVisible()) await showAll.click()
        await expect(failed).toBeVisible({ timeout: 500 })
    }).toPass({ timeout: 20_000 })
    await expect(page.getByText('All clear')).toHaveCount(0)
})

test('a node stops taking new servers from its page, and is deleted in its settings', async ({
    page,
}) => {
    const nodes = await getData<{ id: number; displayName: string }[]>(
        page,
        '/api/admin/nodes?per_page=100'
    )
    const { id } = nodes.find(node => node.displayName === 'E2E Node')!
    await api(page).patch(`/api/admin/nodes/${id}`, {
        is_accepting_servers: true,
    })
    await page.goto(`/admin/nodes/${id}`)
    const badge = page.getByText('Not taking servers')
    await expect(
        page.getByRole('button', { name: 'Stop new servers' })
    ).toBeVisible()
    await expect(page.getByRole('button', { name: 'Delete' })).toHaveCount(0)

    const saved = page.waitForRequest(
        request =>
            request.method() === 'PATCH' &&
            /\/api\/admin\/nodes\/\d+$/.test(request.url())
    )
    await page.getByRole('button', { name: 'Stop new servers' }).click()
    expect((await saved).postDataJSON()).toEqual({
        is_accepting_servers: false,
    })
    await expect(badge).toBeVisible()

    await page
        .getByRole('link', { name: 'Settings', exact: true })
        .first()
        .click()
    await expect(badge).toBeVisible()
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('alertdialog')
    // The name is isolated from the text around it.
    await expect(dialog).toContainText(/Delete .?E2E Node.?\?/)
    await page.keyboard.press('Escape')
    await expect(dialog).toHaveCount(0)

    await page.getByRole('link', { name: 'Overview', exact: true }).click()
    await page.getByRole('button', { name: 'Take new servers' }).click()
    await expect(badge).toHaveCount(0)
})

test('a role that cannot delete servers is not offered to delete them with their node or storage', async ({
    page,
}) => {
    const nodes = await getData<{ id: number; displayName: string }[]>(
        page,
        '/api/admin/nodes?per_page=100'
    )
    const { id } = nodes.find(node => node.displayName === 'E2E Node')!
    const change = (
        url: string,
        apply: (data: Record<string, unknown>) => void
    ) =>
        page.route(url, async route => {
            const response = await route.fetch()
            const body = await response.json()
            apply(body.data)
            await route.fulfill({ response, json: body })
        })
    await change('**/api/client/v1/user', data => {
        data.admin_permissions = ['nodes.read', 'nodes.manage']
    })
    await change(`**/api/admin/nodes/${id}`, data => {
        data.servers_count = 2
    })
    await change('**/api/admin/storages/*/consumers', data => {
        data.restorable_backups = 3
        data.restorable_backup_servers = 1
    })

    await page.goto(`/admin/nodes/${id}/settings`)
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog).toContainText("Your role can't delete servers")
    await expect(dialog.getByRole('checkbox')).toHaveCount(0)
    await page.keyboard.press('Escape')

    await page.goto(`/admin/nodes/${id}/storages`)
    await page.getByRole('button', { name: 'Actions' }).first().click()
    await page.getByRole('menuitem', { name: 'Delete' }).click()
    await expect(dialog).toContainText("Your role can't delete backups")
    await expect(dialog.getByRole('textbox')).toHaveCount(0)
    await expect(
        dialog.getByRole('button', { name: 'Delete storage' })
    ).toBeDisabled()
})

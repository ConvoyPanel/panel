import { expect, test } from '@playwright/test'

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

        return route.fulfill({ status: 400, json: { message: ended } })
    })

    await page.goto('/admin/nodes/create')
    await expect(page.getByText('Waiting for the node')).toBeVisible()

    await page.getByRole('combobox', { name: 'Tags' }).fill('fra,')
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

    const field = page.getByRole('combobox', { name: 'Tags' })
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

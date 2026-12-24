import { expect, test } from '@playwright/test'

import { phone } from './support/touch'
import { storageState } from './support/users'

test.use({
    storageState: storageState('superadmin'),
    ...phone,
    viewport: { width: 852, height: 343 },
})

// 852px is past the desktop breakpoint, and 343px fits three of the sidebar's
// links with nothing to say that there are more.
test('a phone on its side gets the menu drawer, not the sidebar', async ({
    page,
}) => {
    await page.goto('/admin/servers/create')

    await expect(page.getByRole('navigation', { name: 'Main' })).toHaveCount(0)
    await page.getByRole('button', { name: 'Open menu' }).tap()
    await expect(
        page
            .getByRole('navigation', { name: 'Main' })
            .getByRole('link', { name: 'Settings' })
    ).toBeAttached()
    await page.keyboard.press('Escape')

    // Smaller text makes iOS zoom in on a field that is tapped.
    await expect(page.getByLabel('Hostname')).toHaveCSS('font-size', '16px')
})

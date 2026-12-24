import { expect, test } from '@playwright/test'

import { findServer } from './support/api'
import { dragFinger, phone } from './support/touch'
import { LIMITS_SERVER, storageState } from './support/users'

test.use({ storageState: storageState('superadmin'), ...phone })

// The readout needed a mouse: a tap did nothing, and a drag lost it as soon as
// the browser took the gesture for a scroll.
test('a finger reads a graph, and the readout stays', async ({ page }) => {
    const { uuid } = await findServer(page, LIMITS_SERVER)
    const now = Date.now()
    await page.route(
        url => url.pathname === `/api/client/v1/servers/${uuid}/statistics`,
        route =>
            route.fulfill({
                json: {
                    data: Array.from({ length: 60 }, (_, i) => ({
                        cpuUsed: i / 100,
                        memoryUsed: 1024 ** 3,
                        network: { in: 1000 * i, out: 500 * i },
                        disk: { read: 1000, write: 1000 },
                        timestamp: new Date(
                            now - (59 - i) * 60_000
                        ).toISOString(),
                    })),
                },
            })
    )
    await page.goto(`/servers/${uuid}/graphs`)

    const chart = page.locator('[data-slot=metric-chart]').first()
    const plot = chart.locator('[data-chart-plot]')
    const readout = chart.locator('[data-slot=chart-readout]')
    await expect(chart.locator('path').first()).toBeAttached()
    const box = (await plot.boundingBox())!
    const y = box.y + box.height / 2

    await page.touchscreen.tap(box.x + box.width / 2, y)
    await expect(readout).toBeVisible()
    const tapped = await readout.innerText()

    // Over the plot, not under the finger.
    const label = (await readout.boundingBox())!
    expect(label.y + label.height).toBeLessThanOrEqual(box.y)

    await dragFinger(
        page,
        { x: box.x + box.width / 2, y },
        { x: box.x + box.width * 0.9, y: y + 3 }
    )
    await expect(readout).toBeVisible()
    expect(await readout.innerText()).not.toBe(tapped)

    await page.getByRole('heading', { name: 'Graphs' }).tap()
    await expect(readout).toBeHidden()
})

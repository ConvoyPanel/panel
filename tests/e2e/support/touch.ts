import { Page, devices } from '@playwright/test'

const { viewport, userAgent, deviceScaleFactor, isMobile, hasTouch } =
    devices['Pixel 7']

/** A phone in Chromium: the fixtures of `devices['Pixel 7']` a describe may set. */
export const phone = {
    viewport,
    userAgent,
    deviceScaleFactor,
    isMobile,
    hasTouch,
}

interface Point {
    x: number
    y: number
}

/**
 * Drags a finger from one point to another. These are real touches, not mouse
 * events, so the browser takes one for a scroll where the page allows it.
 */
export const dragFinger = async (page: Page, from: Point, to: Point) => {
    const session = await page.context().newCDPSession(page)
    const touch = (type: 'touchStart' | 'touchMove' | 'touchEnd', at?: Point) =>
        session.send('Input.dispatchTouchEvent', {
            type,
            touchPoints: at ? [at] : [],
        })
    const steps = 12

    await touch('touchStart', from)
    for (let step = 1; step <= steps; step++) {
        await touch('touchMove', {
            x: from.x + ((to.x - from.x) * step) / steps,
            y: from.y + ((to.y - from.y) * step) / steps,
        })
        await page.waitForTimeout(16)
    }
    await touch('touchEnd')
}

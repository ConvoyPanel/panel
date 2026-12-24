import { type Page, expect, test } from '@playwright/test'

import { CONSOLE_URL, VncServer, mockSessions } from './support/console'
import {
    customerServer,
    mockState,
    patchServer,
} from './support/customer-server'
import { storageState } from './support/users'

test.use({ storageState: storageState('user') })

const openConsole = async (page: Page, type: 'novnc' | 'xtermjs') => {
    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}/console?type=${type}`)

    return server
}

/** Every VNC connection the page makes, the newest last. */
const serveDisplay = async (page: Page, width = 640, height = 400) => {
    const servers: VncServer[] = []
    await page.routeWebSocket(CONSOLE_URL, socket => {
        servers.push(new VncServer(socket, width, height))
    })

    return servers
}

const shareClipboard = (page: Page, text: string) =>
    page.addInitScript(value => {
        Object.defineProperty(navigator, 'clipboard', {
            value: {
                readText: async () => value,
                writeText: async () => undefined,
            },
        })
    }, text)

test('Paste text presses Shift for the characters that need it', async ({
    page,
}) => {
    await shareClipboard(page, 'aB1!\n')
    await mockState(page, () => ({}))
    await mockSessions(page, 'novnc')
    const servers = await serveDisplay(page)
    await openConsole(page, 'novnc')

    const paste = page.getByRole('button', { name: 'Paste text' })
    await expect(paste).toBeEnabled()
    await paste.click()

    const shift = 0xffe1
    const press = (keysym: number) => [
        { keysym, isDown: true },
        { keysym, isDown: false },
    ]
    const shifted = (keysym: number) => [
        { keysym: shift, isDown: true },
        ...press(keysym),
        { keysym: shift, isDown: false },
    ]
    await expect
        .poll(() => servers[0].keys)
        .toEqual([
            ...press('a'.charCodeAt(0)),
            ...shifted('B'.charCodeAt(0)),
            ...press('1'.charCodeAt(0)),
            ...shifted('!'.charCodeAt(0)),
            ...press(0xff0d),
        ])
})

test('the guest keeps the keyboard after a tool is used', async ({ page }) => {
    await mockState(page, () => ({}))
    await mockSessions(page, 'novnc')
    const servers = await serveDisplay(page)
    await openConsole(page, 'novnc')

    const keys = page.getByRole('button', { name: 'Special keys' })
    await expect(page.locator('canvas')).toBeFocused()
    await keys.click()
    await expect(keys).toHaveAttribute('aria-pressed', 'true')

    const control = page.getByRole('button', { name: 'Ctrl', exact: true })
    await control.click()
    await expect(control).toHaveAttribute('aria-pressed', 'true')

    await page.keyboard.press('Enter')
    await expect(keys).toHaveAttribute('aria-pressed', 'true')
    await expect
        .poll(() => servers[0].keys.map(key => key.keysym))
        .toContain(0xff0d)
})

test('a dropped display keeps its picture and comes back', async ({ page }) => {
    await mockState(page, () => ({}))
    const sessions = await mockSessions(page, 'novnc')
    const servers = await serveDisplay(page)
    await openConsole(page, 'novnc')
    await expect(page.getByRole('button', { name: 'Paste text' })).toBeEnabled()

    await servers[0].drop()
    await expect(page.getByText('Reconnecting…')).toBeVisible()
    await expect(page.locator('[data-picture=last] canvas')).toBeVisible()

    await expect(page.getByText('Reconnecting…')).toBeHidden()
    await expect(page.locator('[data-picture=last]')).toHaveCount(0)
    expect(sessions.count).toBe(2)
})

test('a console of a server that is off offers to start it and opens by itself', async ({
    page,
}) => {
    let powerState: 'running' | 'stopped' = 'stopped'
    let command: string | undefined
    await mockState(page, () => ({ powerState }))
    const sessions = await mockSessions(page, 'novnc')
    const servers = await serveDisplay(page)
    await page.route('**/api/client/servers/*/power', route => {
        command = route.request().postDataJSON().command
        powerState = 'running'

        return route.fulfill({ status: 204 })
    })
    await openConsole(page, 'novnc')

    await expect(page.getByText('is off')).toBeVisible()
    await expect(page.getByText(/agent|Close code/)).toHaveCount(0)
    const before = sessions.count

    await page.getByRole('button', { name: 'Start' }).click()
    await expect(page.getByText('is off')).toBeHidden()
    await expect(page.getByRole('button', { name: 'Paste text' })).toBeEnabled()

    expect(command).toBe('start')
    expect(sessions.count).toBeGreaterThan(before)
    expect(servers.length).toBeGreaterThan(0)
})

test('a console says when the node is away', async ({ page }) => {
    await patchServer(page, () => ({ isNodeUnreachable: true }))
    await mockSessions(page, 'xtermjs')
    await openConsole(page, 'xtermjs')

    await expect(
        page.getByText("This server's node can't be reached")
    ).toBeVisible()
    await expect(page.getByText(/VNC|Close code/)).toHaveCount(0)
})

test('technical words are behind Details', async ({ page }) => {
    await mockState(page, () => ({}))
    await mockSessions(page, 'novnc')
    await page.routeWebSocket(CONSOLE_URL, socket =>
        socket.close({ code: 1011, reason: 'console process failed' })
    )
    await openConsole(page, 'novnc')

    await expect(page.getByText("Couldn't open the console")).toBeVisible()
    await expect(page.getByText('console process failed')).toBeHidden()
    await page.getByText('Details').click()
    await expect(page.getByText('console process failed')).toBeVisible()
})

test('a guest larger than the window can be moved at its own size', async ({
    page,
}) => {
    await mockState(page, () => ({}))
    await mockSessions(page, 'novnc')
    await serveDisplay(page, 2000, 1200)
    await openConsole(page, 'novnc')

    const canvas = page.locator('canvas').first()
    await expect
        .poll(() => canvas.evaluate((c: HTMLCanvasElement) => c.width))
        .toBe(2000)
    const width = () => canvas.evaluate((c: HTMLCanvasElement) => c.clientWidth)
    expect(await width()).toBeLessThanOrEqual(1280)

    await page.getByRole('button', { name: 'Show at actual size' }).click()
    // Clipped to the window at one guest pixel per CSS pixel.
    await expect
        .poll(() => canvas.evaluate((c: HTMLCanvasElement) => c.width))
        .toBe(1280)
    await expect(
        page.getByRole('button', { name: 'Fit to the window' })
    ).toBeVisible()
})

test('the serial terminal has the size the guest believes in', async ({
    page,
}) => {
    await mockState(page, () => ({}))
    await mockSessions(page, 'xtermjs')
    let received = ''
    await page.routeWebSocket(CONSOLE_URL, socket => {
        socket.onMessage(message => {
            received += message.toString()
        })
        // 80 characters fill one line exactly; the ruler shows where it wraps.
        socket.send(`${'x'.repeat(80)}y`)
    })
    await openConsole(page, 'xtermjs')

    const rows = page.locator('.xterm-rows > div')
    await expect(rows).toHaveCount(24)
    const screen = page.locator('.xterm-screen')
    const box = (await screen.boundingBox())!
    // Scaled up: 80 columns are 720 wide in xterm's own letters.
    expect(box.width).toBeGreaterThan(800)
    expect(box.width).toBeLessThanOrEqual(1280)

    await page.getByRole('button', { name: /^Fill the window/ }).click()
    await expect.poll(() => received).toMatch(/stty rows \d+ cols \d+\r/)
    const [, lines, columns] = received.match(/rows (\d+) cols (\d+)/)!
    expect(Number(columns)).toBeGreaterThan(100)
    await expect(rows).toHaveCount(Number(lines))
})

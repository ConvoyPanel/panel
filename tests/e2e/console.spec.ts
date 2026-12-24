import { type Page, expect, test } from '@playwright/test'

import {
    CONSOLE_URL,
    VncServer,
    mockSessions,
    routeDisplay,
    serveDisplay,
} from './support/console'
import {
    customerServer,
    finishedAction,
    mockState,
    patchServer,
    pendingAction,
} from './support/customer-server'
import { storageState } from './support/users'

test.use({ storageState: storageState('user') })

const openConsole = async (page: Page, type: 'novnc' | 'xtermjs') => {
    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}/console?type=${type}`)

    return server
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

    const before = sessions.count

    await servers.at(-1)!.drop()
    await expect(page.getByText('Reconnecting…')).toBeVisible()
    await expect(page.locator('[data-picture=last] canvas')).toBeVisible()

    await expect(page.getByText('Reconnecting…')).toBeHidden()
    await expect(page.locator('[data-picture=last]')).toHaveCount(0)
    expect(sessions.count).toBe(before + 1)
})

test('a console of a server that is off offers to start it and opens by itself', async ({
    page,
}) => {
    let powerState: 'running' | 'stopped' = 'stopped'
    let command: string | undefined
    await mockState(page, () => ({ powerState }))
    const sessions = await mockSessions(page, 'novnc')
    let hasShown = false
    await routeDisplay(page, socket => {
        if (powerState === 'stopped') {
            return socket.close({ code: 1011, reason: 'VM is not running' })
        }
        hasShown = true

        return new VncServer(socket, 640, 400)
    })
    await page.route('**/api/client/v1/servers/*/power', route => {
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
    expect(hasShown).toBe(true)
})

const WAITING = 'Waiting for the server to start'

test('a console opened during a restart waits for the server', async ({
    page,
}) => {
    let step: 'stopping' | 'off' | 'started' = 'stopping'
    await mockState(page, () => ({
        powerState: step === 'off' ? 'stopped' : 'running',
        pendingPowerAction:
            step === 'started' ? null : pendingAction('restart'),
        lastPowerAction: step === 'started' ? finishedAction('restart') : null,
    }))
    const sessions = await mockSessions(page, 'novnc')
    const servers = await serveDisplay(page)
    const server = await customerServer(page)

    // From inside the panel, so the state is known when the console opens.
    await page.goto(`/servers/${server.uuidShort}`)
    await expect(page.getByRole('button', { name: 'Restarting' })).toBeVisible()
    await page.getByRole('button', { name: 'Open console' }).click()
    await page.getByRole('link', { name: /^Display/ }).click()

    await expect(page.getByText(WAITING)).toBeVisible()
    step = 'off'
    await page.waitForTimeout(2_500)
    await expect(page.getByText(WAITING)).toBeVisible()
    expect(sessions.count).toBe(0)

    step = 'started'
    await expect(page.getByRole('button', { name: 'Paste text' })).toBeEnabled()
    await expect(page.getByText(WAITING)).toBeHidden()
    expect(servers).toHaveLength(1)
})

test('a console that was opened too early waits as well', async ({ page }) => {
    let isRestarting = false
    let isUp = false
    await mockState(page, () => ({
        powerState: isRestarting && !isUp ? 'stopped' : 'running',
        pendingPowerAction:
            isRestarting && !isUp ? pendingAction('restart') : null,
    }))
    await mockSessions(page, 'novnc')
    await routeDisplay(page, socket => {
        // The page still has the reading from before the restart.
        if (!isUp) {
            isRestarting = true

            return socket.close({
                code: 1011,
                reason: 'console process failed: VM 163 not running',
            })
        }

        return new VncServer(socket, 640, 400)
    })
    const texts: string[] = []
    await page.exposeFunction('note', (text: string) => texts.push(text))
    await page.addInitScript(() => {
        new MutationObserver(() => {
            const text = document.querySelector('main [role=status]')
            if (text) (window as any).note(text.textContent)
        }).observe(document, { subtree: true, childList: true })
    })
    await openConsole(page, 'novnc')

    await expect(page.getByText(WAITING)).toBeVisible()
    isUp = true
    await expect(page.getByRole('button', { name: 'Paste text' })).toBeEnabled()
    expect(texts.join()).not.toContain("Couldn't open the console")
})

test('a console opens again when the restart was over before anybody asked', async ({
    page,
}) => {
    let tries = 0
    await mockState(page, () => ({
        lastPowerAction: tries > 0 ? finishedAction('restart') : null,
    }))
    await mockSessions(page, 'novnc')
    await routeDisplay(page, socket => {
        tries += 1
        if (tries === 1) {
            return socket.close({ code: 1011, reason: 'VM 163 not running' })
        }

        return new VncServer(socket, 640, 400)
    })
    await openConsole(page, 'novnc')

    await expect(page.getByRole('button', { name: 'Paste text' })).toBeEnabled()
    expect(tries).toBe(2)
})

test('a server that takes long to shut down can be looked at', async ({
    page,
}) => {
    await mockState(page, () => ({
        pendingPowerAction: pendingAction('restart', 45),
    }))
    await mockSessions(page, 'novnc')
    await serveDisplay(page)
    await openConsole(page, 'novnc')

    await expect(page.getByRole('button', { name: 'Paste text' })).toBeEnabled()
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

test('a console of a server that gets suspended says so, and opens after that', async ({
    page,
}) => {
    let isSuspended = false
    const refusal = {
        status: 409,
        json: {
            code: 'server_suspended',
            message: 'This server is suspended.',
        },
    }
    await mockState(page, () => ({}))
    const sessions = await mockSessions(page, 'novnc')
    const servers = await serveDisplay(page)
    for (const path of ['state', 'create-console-session']) {
        await page.route(`**/api/client/v1/servers/*/${path}`, route =>
            isSuspended ? route.fulfill(refusal) : route.fallback()
        )
    }
    await patchServer(page, () => ({
        isNodeUnreachable: false,
        suspendedAt: isSuspended ? '2026-12-24T10:00:00Z' : null,
        suspensionReason: isSuspended ? 'Invoice 1042 is unpaid.' : null,
    }))
    await openConsole(page, 'novnc')
    const paste = page.getByRole('button', { name: 'Paste text' })
    await expect(paste).toBeEnabled()

    isSuspended = true
    const before = sessions.count
    await servers.at(-1)!.drop()
    const notice = page.getByText('This server is suspended', { exact: true })
    await expect(notice).toBeVisible()
    await expect(page.getByText('Invoice 1042 is unpaid.')).toBeVisible()
    await expect(page.getByText('Reconnecting…')).toHaveCount(0)
    expect(sessions.count).toBe(before)

    isSuspended = false
    await expect(paste).toBeEnabled()
    await expect(notice).toBeHidden()
    await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('a console the panel refuses says why instead of trying again', async ({
    page,
}) => {
    let isRefused = false
    let refusals = 0
    const reason =
        "Convoy can't tell whether the VM with VMID 104 is this server's, so it left it alone."
    await mockState(page, () => ({}))
    await mockSessions(page, 'novnc')
    const servers = await serveDisplay(page)
    await page.route('**/create-console-session', route => {
        if (!isRefused) return route.fallback()
        refusals += 1

        return route.fulfill({
            status: 409,
            json: { code: 'guest_not_recognized', message: reason },
        })
    })
    await openConsole(page, 'novnc')
    const paste = page.getByRole('button', { name: 'Paste text' })
    await expect(paste).toBeEnabled()

    isRefused = true
    await servers.at(-1)!.drop()
    await expect(page.getByText(reason)).toBeVisible()
    // Longer than the second attempt after a dropped console takes.
    await page.waitForTimeout(2500)
    await expect(page.getByText(reason)).toBeVisible()
    expect(refusals).toBe(1)

    isRefused = false
    await page.getByRole('button', { name: 'Try again' }).click()
    await expect(paste).toBeEnabled()
    await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('technical words are behind Details', async ({ page }) => {
    await mockState(page, () => ({}))
    await mockSessions(page, 'novnc')
    await routeDisplay(page, socket =>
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

import { type Page, type WebSocketRoute, expect, test } from '@playwright/test'

import { CONSOLE_URL, mockSessions, serveDisplay } from './support/console'
import {
    customerServer,
    mockState,
    patchServer,
} from './support/customer-server'
import { dragFinger, phone } from './support/touch'
import { storageState } from './support/users'

test.use({ ...phone, storageState: storageState('user') })

const openConsole = async (page: Page, type: 'novnc' | 'xtermjs') => {
    await mockState(page, () => ({}))
    await patchServer(page, () => ({ isNodeUnreachable: false }))
    await mockSessions(page, type)
    const server = await customerServer(page)
    await page.goto(`/servers/${server.uuidShort}/console?type=${type}`)
}

/** A serial console. What the terminal sends ends up in `sent`. */
const serveSerial = async (page: Page, output: string) => {
    const line: { socket?: WebSocketRoute; sent: string } = { sent: '' }
    await page.routeWebSocket(CONSOLE_URL, socket => {
        line.socket = socket
        socket.onMessage(message => {
            line.sent += message.toString()
        })
        socket.send(output)
    })

    return line
}

const key = (page: Page, name: string) =>
    page.getByRole('toolbar', { name: 'Keys' }).getByRole('button', {
        name,
        exact: true,
    })

const field = (page: Page) => page.getByLabel('Keyboard input')

test('a tap opens the keyboard, and the bar has the keys it lacks', async ({
    page,
}) => {
    const line = await serveSerial(page, 'web-01 login: ')
    await openConsole(page, 'xtermjs')
    await expect(page.locator('.xterm-rows')).toContainText('web-01 login:')

    await page.locator('.xterm').tap()
    await expect(field(page)).toBeFocused()
    await expect(page.locator('.xterm-helper-textarea')).not.toBeFocused()

    const sends = async (value: string) => {
        await expect.poll(() => line.sent).toBe(value)
        line.sent = ''
    }

    await page.keyboard.insertText('root')
    await page.keyboard.press('Enter')
    await sends('root\r')

    // Deleting works however little was typed.
    await page.keyboard.press('Backspace')
    await page.keyboard.press('Backspace')
    await sends('\x7f\x7f')

    // A phone's own punctuation.
    await page.keyboard.insertText('echo \u201cit\u2019s\u201d')
    await sends('echo "it\'s"')

    await key(page, 'Esc').tap()
    await key(page, 'Tab').tap()
    await key(page, 'Up').tap()
    await sends('\x1b\t\x1b[A')

    // Held for one key, then released.
    await key(page, 'Ctrl').tap()
    await expect(key(page, 'Ctrl')).toHaveAttribute('aria-pressed', 'true')
    await page.keyboard.insertText('x')
    await expect(key(page, 'Ctrl')).toHaveAttribute('aria-pressed', 'false')
    await page.keyboard.insertText('x')
    await sends('\x18x')

    await key(page, 'Ctrl').tap()
    await key(page, 'Right').tap()
    await key(page, 'Alt').tap()
    await page.keyboard.insertText('b')
    await sends('\x1b[1;5C\x1bb')

    await key(page, 'More keys').tap()
    await key(page, 'F10').tap()
    await key(page, 'PgDn').tap()
    await key(page, 'Shift').tap()
    await key(page, 'Tab').tap()
    await sends('\x1b[21~\x1b[6~\x1b[Z')

    // The keyboard stayed open the whole time.
    await expect(field(page)).toBeFocused()
})

test('a word that is still being composed is corrected in the guest', async ({
    page,
}) => {
    const line = await serveSerial(page, '$ ')
    await openConsole(page, 'xtermjs')
    await page.locator('.xterm').tap()
    await expect(field(page)).toBeFocused()

    // As Android's keyboard types: a word grows, and is replaced as a whole.
    const keyboard = await page.context().newCDPSession(page)
    const compose = (text: string) =>
        keyboard.send('Input.imeSetComposition', {
            text,
            selectionStart: text.length,
            selectionEnd: text.length,
        })
    await compose('l')
    await compose('ls')
    await expect.poll(() => line.sent).toBe('ls')
    await compose('lsblk')
    await compose('lsof')
    await keyboard.send('Input.insertText', { text: 'lsof' })
    await expect.poll(() => line.sent).toBe('lsblk\x7f\x7f\x7fof')

    await page.keyboard.insertText(' ')
    await expect.poll(() => line.sent).toBe('lsblk\x7f\x7f\x7fof ')
})

test('a finger scrolls the terminal, or the program in it', async ({
    page,
}) => {
    const lines = Array.from({ length: 200 }, (_, index) => `line ${index}`)
    const line = await serveSerial(page, lines.join('\r\n'))
    await openConsole(page, 'xtermjs')
    const rows = page.locator('.xterm-rows')
    await expect(rows).toContainText('line 199')

    const box = (await page.locator('.xterm-screen').boundingBox())!
    const x = box.x + box.width / 2
    const drag = (from: number, to: number) =>
        dragFinger(
            page,
            { x, y: box.y + box.height * from },
            { x, y: box.y + box.height * to }
        )
    await drag(0.1, 0.9)
    await expect(rows).not.toContainText('line 199')
    // A drag isn't a tap.
    await expect(field(page)).not.toBeFocused()

    // In less or vim, the program has the lines.
    line.socket!.send('\x1b[?1049h\x1b[Hless')
    await expect(rows).toContainText('less')
    line.sent = ''
    await drag(0.9, 0.1)
    await expect.poll(() => line.sent).toMatch(/^(\x1b\[B){5,}$/)
})

test('the console makes room for the keyboard', async ({ page }) => {
    // Chromium has no keyboard to open here, so its viewport is made smaller.
    await page.addInitScript(() => {
        const viewport = window.visualViewport!
        let height: number | null = null
        const real = Object.getOwnPropertyDescriptor(
            Object.getPrototypeOf(viewport),
            'height'
        )!
        Object.defineProperty(viewport, 'height', {
            get: () => height ?? real.get!.call(viewport),
        })
        Object.assign(window, {
            openKeyboard: (value: number) => {
                height = value
                viewport.dispatchEvent(new Event('resize'))
            },
        })
    })
    const text = Array.from({ length: 24 }, (_, index) => `row ${index}`)
    await serveSerial(page, text.join('\r\n'))
    await openConsole(page, 'xtermjs')
    await expect(page.locator('.xterm-rows')).toContainText('row 23')

    const resize = (height: number) =>
        page.evaluate(
            value =>
                (
                    window as unknown as { openKeyboard: (v: number) => void }
                ).openKeyboard(value),
            height
        )
    const bottomOf = async (name: string) => {
        const box = (await key(page, name).boundingBox())!

        return box.y + box.height
    }

    await resize(420)
    await expect.poll(() => bottomOf('Esc')).toBeLessThanOrEqual(420)

    // Too low for 24 lines, it shows the one with the cursor.
    await resize(230)
    await expect.poll(() => bottomOf('Esc')).toBeLessThanOrEqual(230)
    const last = page.locator('.xterm-rows > div').last()
    await expect(last).toHaveText('row 23')
    await expect
        .poll(async () => {
            const row = (await last.boundingBox())!
            const bar = (await key(page, 'Esc').boundingBox())!

            return row.y + row.height <= bar.y && row.height >= 8
        })
        .toBe(true)
})

test('the same bar types into a display', async ({ page }) => {
    const servers = await serveDisplay(page)
    await openConsole(page, 'novnc')
    await expect(key(page, 'Esc')).toBeEnabled()
    await page.locator('canvas').first().tap()
    await expect(field(page)).toBeFocused()

    const press = (keysym: number) => [
        { keysym, isDown: true },
        { keysym, isDown: false },
    ]
    const around = (modifier: number, keysym: number) => [
        { keysym: modifier, isDown: true },
        ...press(keysym),
        { keysym: modifier, isDown: false },
    ]
    await page.keyboard.insertText('aB')
    await page.keyboard.press('Enter')
    await key(page, 'Down').tap()
    await key(page, 'Ctrl').tap()
    await page.keyboard.insertText('d')
    await key(page, 'More keys').tap()
    await key(page, 'Super').tap()

    await expect
        .poll(() => servers[0].keys)
        .toEqual([
            ...press(0x61),
            ...around(0xffe1, 0x42),
            ...press(0xff0d),
            ...press(0xff54),
            ...around(0xffe3, 0x64),
            ...press(0xffeb),
        ])
    await expect(field(page)).toBeFocused()
})

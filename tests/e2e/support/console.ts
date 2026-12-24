import type { Page, WebSocketRoute } from '@playwright/test'

export const CONSOLE_URL = 'wss://127.0.0.1:2999/console'

/** Answers the panel's request for a console session. Returns how often it was asked. */
export const mockSessions = async (page: Page, type: 'novnc' | 'xtermjs') => {
    const sessions = { count: 0 }
    await page.route('**/create-console-session', route => {
        sessions.count += 1

        return route.fulfill({
            json: {
                data: {
                    url: CONSOLE_URL,
                    token: 'token',
                    protocol: 1,
                    type,
                    password: null,
                },
            },
        })
    })

    return sessions
}

export interface Key {
    keysym: number
    isDown: boolean
}

const text = (value: string) => Buffer.from(value, 'latin1')

/** The smallest VNC server noVNC connects to. It shows one color and records keys. */
export class VncServer {
    keys: Key[] = []
    private buffer = Buffer.alloc(0)
    private step: 'version' | 'security' | 'init' | 'messages' = 'version'

    constructor(
        private socket: WebSocketRoute,
        private width: number,
        private height: number
    ) {
        socket.onMessage(message => this.receive(Buffer.from(message)))
        socket.send(text('RFB 003.008\n'))
    }

    drop() {
        return this.socket.close({ code: 1011, reason: 'lost' })
    }

    private receive(message: Buffer) {
        this.buffer = Buffer.concat([this.buffer, message])
        while (this.next());
    }

    private take(length: number) {
        const taken = this.buffer.subarray(0, length)
        this.buffer = this.buffer.subarray(length)

        return taken
    }

    private next(): boolean {
        const { buffer } = this

        switch (this.step) {
            case 'version':
                if (buffer.length < 12) return false
                this.take(12)
                this.step = 'security'
                this.socket.send(Buffer.from([1, 1]))

                return true
            case 'security':
                if (buffer.length < 1) return false
                this.take(1)
                this.step = 'init'
                this.socket.send(Buffer.alloc(4))

                return true
            case 'init':
                if (buffer.length < 1) return false
                this.take(1)
                this.step = 'messages'
                this.socket.send(this.serverInit())
                this.socket.send(this.picture())

                return true
            case 'messages':
                return this.message()
        }
    }

    private message(): boolean {
        const { buffer } = this
        if (buffer.length < 4) return false

        const lengths: Record<number, number> = {
            0: 20,
            2: 4 + 4 * buffer.readUInt16BE(2),
            3: 10,
            4: 8,
            5: 6,
        }
        const length = lengths[buffer[0]]
        if (length === undefined) throw new Error(`message ${buffer[0]}`)
        if (buffer.length < length) return false

        const message = this.take(length)
        if (message[0] === 4) {
            this.keys.push({
                keysym: message.readUInt32BE(4),
                isDown: message[1] === 1,
            })
        }

        return true
    }

    private serverInit() {
        const name = text('guest')
        const init = Buffer.alloc(24)
        init.writeUInt16BE(this.width, 0)
        init.writeUInt16BE(this.height, 2)
        // 32 bits, depth 24, little endian, true color, 8 bits each.
        init.set([32, 24, 0, 1, 0, 255, 0, 255, 0, 255, 16, 8, 0], 4)
        init.writeUInt32BE(name.length, 20)

        return Buffer.concat([init, name])
    }

    /** One raw rectangle over the whole screen. */
    private picture() {
        const head = Buffer.alloc(16)
        head.writeUInt16BE(1, 2)
        head.writeUInt16BE(this.width, 8)
        head.writeUInt16BE(this.height, 10)

        return Buffer.concat([
            head,
            Buffer.alloc(this.width * this.height * 4, 0x66),
        ])
    }
}

/** Answers the console's connections in place of the node. */
export const routeDisplay = async (
    page: Page,
    answer: (socket: WebSocketRoute) => unknown
) => {
    await page.routeWebSocket(CONSOLE_URL, answer)
    // noVNC only takes a socket whose own class has `send` and the rest, and
    // the one Playwright puts in its place inherits them.
    await page.addInitScript(() => {
        const { constructor: _, ...inherited } =
            Object.getOwnPropertyDescriptors(
                Object.getPrototypeOf(WebSocket.prototype)
            )
        Object.defineProperties(WebSocket.prototype, inherited)
    })
}

/** Shows a guest on every connection the page makes, the newest last. */
export const serveDisplay = async (page: Page, width = 640, height = 400) => {
    const servers: VncServer[] = []
    await routeDisplay(page, socket => {
        servers.push(new VncServer(socket, width, height))
    })

    return servers
}

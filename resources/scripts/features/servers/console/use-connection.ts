import {
    readServerState,
    refreshServerState,
} from '@/features/servers/detail/api.ts'
import { hasJustStarted, isStarting } from '@/features/servers/power-state.ts'
import { t } from '@lingui/core/macro'
import RFB from '@novnc/novnc'
import type { Terminal } from '@xterm/xterm'
import { type RefObject, useCallback, useEffect, useRef, useState } from 'react'

import { type ConsoleType, createConsoleSession } from './api'
import {
    type Closure,
    type Failure,
    blockedByBrowser,
    dropped,
    isBlockedByBrowser,
    isVerdict,
    neverOpened,
    neverStarted,
    refusedByPanel,
} from './diagnosis.ts'
import type { Readiness } from './use-readiness.ts'

const protocols = (token: string) => ['anchor.v1', `anchor.session.${token}`]

/** Seconds before each attempt to get a console back, about a minute in all. */
const RETRY_DELAYS = [1, 1, 2, 4, 8, 15, 15, 15]

/** A console that lived this long gets every attempt again when it drops. */
const SETTLED_MS = 10_000

type Phase =
    | { name: 'connecting' }
    | { name: 'connected' }
    /** Gone or not there yet, and worth another try by itself. */
    | { name: 'waiting'; failure: Failure | null }
    | { name: 'failed'; failure: Failure }

interface Options {
    serverUuid: string
    type: ConsoleType
    readiness: Readiness
    target: RefObject<HTMLDivElement | null>
    /** The serial console writes to it. Null on the display console. */
    terminal: Terminal | null
    isTouch: boolean
    onClipboard: (text: string) => void
}

/** Leaves the guest's last picture where noVNC drew it, for as long as it's away. */
const keepPicture = (target: HTMLElement, canvas: HTMLCanvasElement) => {
    dropPicture(target)

    const frame = document.createElement('div')
    frame.dataset.picture = 'last'
    // noVNC sized it for its own container.
    canvas.removeAttribute('style')
    frame.append(canvas)
    target.append(frame)
}

const dropPicture = (target: HTMLElement) =>
    target.querySelector('[data-picture=last]')?.remove()

/**
 * Whether a console that didn't open was only opened too early. It asks,
 * because the last reading can be from before the restart.
 */
const isEarly = (serverUuid: string) =>
    readServerState(serverUuid).then(
        state => isStarting(state) || hasJustStarted(state),
        () => false
    )

/**
 * Opens a console and keeps it open: it comes back by itself after a restart
 * and after the connection drops, and waits while the server is off.
 */
const useConnection = ({
    serverUuid,
    type,
    readiness,
    target,
    terminal,
    isTouch,
    onClipboard,
}: Options) => {
    const [phase, setPhase] = useState<Phase>({ name: 'connecting' })
    const [attempt, setAttempt] = useState(0)
    const [rfb, setRfb] = useState<RFB | null>(null)
    /** Whether this page has shown the guest, so there is something to keep. */
    const [hasShown, setHasShown] = useState(false)
    const socket = useRef<WebSocket | null>(null)
    const retries = useRef(0)
    /** The server started, or the console worked, while this page was open. */
    const isExpected = useRef(false)

    const canTry = readiness === 'running' || readiness === 'checking'
    const canTryNow = useRef(canTry)
    canTryNow.current = canTry
    const clipboard = useRef(onClipboard)
    clipboard.current = onClipboard

    const reconnect = useCallback(() => {
        retries.current = 0
        setAttempt(value => value + 1)
    }, [])

    useEffect(() => {
        const element = target.current
        if (!element || (type === 'xtermjs' && !terminal)) return

        if (!canTryNow.current) {
            setPhase({ name: 'waiting', failure: null })

            return
        }

        let isDisposed = false
        let display: RFB | null = null
        let connection: WebSocket | null = null
        let startedAt = 0
        const cleanups: (() => void)[] = []

        const fail = async (failure: Failure, isFinal = false) => {
            if (isDisposed) return

            if (!isFinal && !isExpected.current) {
                setPhase({ name: 'connecting' })
                const isWorthWaiting = await isEarly(serverUuid)
                if (isDisposed) return

                isExpected.current = isWorthWaiting
            }

            setPhase(
                isExpected.current && !isFinal
                    ? { name: 'waiting', failure }
                    : { name: 'failed', failure }
            )
        }
        const established = () => {
            if (startedAt) return

            startedAt = Date.now()
            isExpected.current = true
            setHasShown(true)
            setPhase({ name: 'connected' })
        }

        const connect = async () => {
            setPhase({ name: 'connecting' })
            const session = await createConsoleSession(serverUuid, type)
            if (isDisposed) return

            if (isBlockedByBrowser(session.url)) {
                return fail(blockedByBrowser(session.url), true)
            }

            // noVNC would open this itself, but it reports a disconnect as a
            // bare boolean, so the agent's close frame, the one thing that says
            // why a session died, never reaches the panel. Opening it here and
            // handing RFB the socket (noVNC accepts one in place of a URL)
            // keeps that diagnostic on the display console too.
            connection = new WebSocket(session.url, protocols(session.token))
            connection.binaryType = 'arraybuffer'
            socket.current = connection

            // Added as listeners rather than as `on*` handlers, which RFB
            // assigns for itself when it attaches.
            let openedAt = 0
            let closure: Closure | null = null
            connection.addEventListener('open', () => {
                openedAt = Date.now()
            })
            connection.addEventListener('close', event => {
                closure = { code: event.code, reason: event.reason.trim() }
            })

            const ended = async () => {
                if (isDisposed) return

                const hasSettled =
                    openedAt > 0 && Date.now() - openedAt > SETTLED_MS
                if (hasSettled) retries.current = 0

                // A serial console that stayed open worked, however silent the
                // guest was on it.
                if (startedAt || (hasSettled && type === 'xtermjs')) {
                    isExpected.current = true

                    return fail(dropped(closure))
                }

                // The agent ends every session with a close frame carrying its
                // own diagnostic. Without one nothing on the node was asked.
                await fail(
                    openedAt || closure?.reason
                        ? neverStarted(type, closure)
                        : await neverOpened(session.url, closure)
                )
            }

            if (type === 'novnc') {
                const next = new RFB(element, connection)
                display = next
                // A desktop that follows a phone's keyboard is laid out again
                // each time it opens.
                next.resizeSession = !isTouch
                next.background = 'rgb(9 9 11)'
                // A phone types into a field of its own.
                next.focusOnClick = !isTouch
                let canvas: HTMLCanvasElement | null = null
                next.addEventListener('credentialsrequired', event => {
                    if (
                        event.detail.types.includes('password') &&
                        session.password
                    ) {
                        next.sendCredentials({
                            password: session.password,
                            username: '',
                            target: '',
                        })
                    }
                })
                // Unlike the socket's `open`, this fires only once RFB has
                // actually handshaken with the VNC server, so it does mean the
                // console came up.
                next.addEventListener('connect', () => {
                    dropPicture(element)
                    canvas = element.querySelector('canvas')
                    established()
                    setRfb(next)
                    if (!isTouch) next.focus()
                })
                next.addEventListener('clipboard', event => {
                    if (event.detail.text) clipboard.current(event.detail.text)
                })
                next.addEventListener('disconnect', () => {
                    setRfb(null)
                    if (canvas) keepPicture(element, canvas)
                    void ended()
                })

                return
            }

            // NOT proof the console works: the agent upgrades the socket and
            // only then spawns the console process, so this fires even when
            // that process is about to fail. Only bytes off the wire prove
            // there is a console on the other end.
            connection.addEventListener('open', () => {
                setPhase({ name: 'connected' })
                // A serial console is legitimately silent until something in
                // the guest writes to it, so say so rather than poke the guest
                // with a newline it never asked for. Reconnecting mid-command,
                // that keystroke would run whatever was typed.
                terminal?.writeln(
                    `\x1b[2m${
                        isExpected.current
                            ? t`Connected again.`
                            : t`Connected. This screen stays blank until the server writes to the serial port; press Enter to prompt it.`
                    }\x1b[0m`
                )
            })
            connection.addEventListener('message', event => {
                established()
                terminal?.write(
                    event.data instanceof ArrayBuffer
                        ? new Uint8Array(event.data)
                        : event.data
                )
            })
            connection.addEventListener('close', () => void ended())
            const input = terminal?.onData(data => {
                if (connection?.readyState === WebSocket.OPEN) {
                    connection.send(data)
                }
            })
            cleanups.push(() => input?.dispose())
        }

        connect().catch(error => {
            const isFinal = isVerdict(error)
            // The state says the same, and when it's over.
            if (isFinal) void refreshServerState(serverUuid)
            void fail(refusedByPanel(error), isFinal)
        })

        return () => {
            isDisposed = true
            cleanups.forEach(cleanup => cleanup())
            setRfb(null)
            if (display) display.disconnect()
            else connection?.close()
            socket.current = null
        }
    }, [attempt, serverUuid, type, terminal, target, isTouch])

    // A server that comes up while the page is open is worth waiting for: the
    // console is there a moment after the guest is.
    const wasRunning = useRef<boolean | null>(null)
    useEffect(() => {
        if (readiness === 'checking') return

        const isRunning = readiness === 'running'
        const cameUp = isRunning && wasRunning.current === false
        wasRunning.current = isRunning

        if (cameUp) {
            isExpected.current = true
            retries.current = 0
        }
    }, [readiness])

    const isWaiting = phase.name === 'waiting'
    const waitingFailure = isWaiting ? phase.failure : null
    useEffect(() => {
        if (!isWaiting || !canTry) return

        const delay = RETRY_DELAYS[retries.current]
        if (delay === undefined) {
            if (waitingFailure) {
                setPhase({ name: 'failed', failure: waitingFailure })
            }

            return
        }

        const timer = setTimeout(
            () => {
                retries.current += 1
                setAttempt(value => value + 1)
            },
            // Nothing failed yet: the server was off when the page opened.
            waitingFailure ? delay * 1000 : 0
        )

        return () => clearTimeout(timer)
    }, [isWaiting, waitingFailure, canTry])

    // A console that gave up while the server was off or suspended, or its node
    // away.
    const isFailed = phase.name === 'failed'
    const couldTry = useRef(canTry)
    useEffect(() => {
        const isBack = canTry && !couldTry.current
        couldTry.current = canTry

        if (isBack && isFailed) reconnect()
    }, [canTry, isFailed, reconnect])

    return {
        rfb,
        isConnected: phase.name === 'connected',
        hasShown,
        failure: phase.name === 'failed' ? phase.failure : null,
        reconnect,
    }
}

export default useConnection

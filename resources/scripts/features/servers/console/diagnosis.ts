import { getApiErrorCode, getApiErrorMessage } from '@/utils/http.ts'
import type { MessageDescriptor } from '@lingui/core'
import { i18n } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import type { AxiosError } from 'axios'

import type { ConsoleType } from './api'

/** Why a console isn't open. */
export interface Failure {
    /** For whoever uses the server. */
    message: string
    /** For whoever runs the node: shown behind Details. */
    details?: string[]
    /** The panel's, when it's the one that refused. */
    code?: string
}

/** How a console's WebSocket ended, as far as the browser can tell. */
export interface Closure {
    code: number
    reason: string
}

// A console that exits on its own closes cleanly, so "clean" here means the
// process ended, not that all is well.
const closeCodes: Record<number, MessageDescriptor> = {
    1000: msg`Close code 1000: the console process exited`,
    1005: msg`Close code 1005: the console process exited without a status`,
    1006: msg`Close code 1006: the connection dropped without a close frame`,
    1011: msg`Close code 1011: the agent reported an internal error`,
}

/** The agent's own words, then the close code. */
const closureDetails = (closure: Closure | null): string[] => {
    if (!closure) return []

    const { code, reason } = closure

    return [
        ...(reason ? [reason] : []),
        code in closeCodes ? i18n._(closeCodes[code]) : t`Close code ${code}`,
    ]
}

/** The address the browser itself has to reach, named so it can be checked. */
const agentHost = (url: string) => {
    try {
        return new URL(url).host
    } catch {
        return url
    }
}

/**
 * Whether the agent answers this browser at all.
 *
 * A WebSocket that never opens cannot say why: a refused upgrade, a certificate
 * the browser will not trust and a host that does not resolve all arrive as the
 * same empty failure. An ordinary request to the agent's health endpoint tells
 * them apart: the response is opaque without CORS, but whether one arrives is
 * the entire question.
 */
const reachable = async (url: string) => {
    try {
        const health = new URL(url)
        health.protocol = health.protocol === 'wss:' ? 'https:' : 'http:'
        health.pathname = '/health'
        health.search = ''
        await fetch(health, { mode: 'no-cors', cache: 'no-store' })

        return true
    } catch {
        return false
    }
}

/**
 * A browser refuses an insecure socket from a secure page before it sends
 * anything. This is a property of the agent's address, not a fault.
 */
export const isBlockedByBrowser = (url: string) =>
    window.location.protocol === 'https:' && url.startsWith('ws:')

export const blockedByBrowser = (url: string): Failure => {
    const host = agentHost(url)

    return {
        message: t`Browsers block this console because its connection isn't encrypted. Contact your provider.`,
        details: [
            t`The panel is served over HTTPS and the console at ${host} isn't. Give this Anchor an https:// public URL.`,
        ],
    }
}

// Reasons about the agent or its relay are for whoever runs the node.
const isAboutAgent = (error: unknown) =>
    /^(anchor|relay)_/.test(getApiErrorCode(error) ?? '')

/** Whether asking the panel again gets the same answer: it's about the server. */
export const isVerdict = (error: unknown): boolean => {
    const status = (error as AxiosError | null)?.response?.status ?? 0

    return (
        status >= 400 &&
        status < 500 &&
        ![408, 429].includes(status) &&
        !isAboutAgent(error)
    )
}

/** The panel refused to hand out a session. */
export const refusedByPanel = (error: unknown): Failure => {
    const reason = getApiErrorMessage(error, '')
    // Without an answer from the panel, it's what the browser says went wrong.
    const detail = reason || (error instanceof Error ? error.message : '')

    if (!reason || isAboutAgent(error)) {
        return {
            message: t`The console isn't available right now. Try again. If it keeps happening, contact your provider.`,
            details: detail ? [detail] : undefined,
        }
    }

    return { message: reason, code: getApiErrorCode(error) ?? undefined }
}

/** The socket never opened, so nothing on the node was asked about the VM. */
export const neverOpened = async (
    url: string,
    closure: Closure | null
): Promise<Failure> => {
    const host = agentHost(url)
    const answered = await reachable(url)

    return {
        message: answered
            ? t`The console didn't open. Try again. If it keeps happening, contact your provider.`
            : t`This browser can't reach the console of this server. Check your connection, then try again. If it keeps happening, contact your provider.`,
        details: [
            answered
                ? t`${host} answered this browser but refused the console session. The panel and the agent may no longer share a secret, or the session may have expired before it was used.`
                : t`${host} could not be reached from this browser. The agent has to be reachable from here, not only from the panel, with a certificate this browser already trusts.`,
            ...closureDetails(closure),
        ],
    }
}

/** The agent took the session, but no console came up behind it. */
export const neverStarted = (
    type: ConsoleType,
    closure: Closure | null
): Failure => {
    // Every VM has a display, but a serial console needs a serial device on it
    // and a login prompt bound to that device inside the guest.
    if (type === 'xtermjs') {
        return {
            message: t`The serial terminal didn't answer. It needs a login prompt on the server's serial port. The display console works without one.`,
            details: closureDetails(closure),
        }
    }

    return {
        message: t`The console didn't open. Try again. If it keeps happening, contact your provider.`,
        details: closure?.reason
            ? closureDetails(closure)
            : [
                  t`The agent accepted the session but the VNC handshake never finished, which usually means the one-time password was refused. noVNC logs the step it stopped on to the browser console.`,
                  ...closureDetails(closure),
              ],
    }
}

/** It worked, dropped, and every attempt to get it back failed. */
export const dropped = (closure: Closure | null): Failure => ({
    message: t`The connection dropped and didn't come back. Try again. If it keeps happening, contact your provider.`,
    details: closureDetails(closure),
})

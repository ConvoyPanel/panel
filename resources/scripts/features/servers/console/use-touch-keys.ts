import type RFB from '@novnc/novnc'
import type { Terminal } from '@xterm/xterm'
import { useEffect, useRef, useState } from 'react'

import { pressKeystroke, typeText } from './display-keys.ts'
import {
    type Modifier,
    type SpecialKey,
    characterSequence,
    keySequence,
    specialKeystroke,
} from './guest-keys.ts'
import { keystrokes } from './keystrokes.ts'

/**
 * Sends what a phone's keyboard and the bar on top of it type to whichever
 * console is open. Ctrl, Alt and Shift are held for the next key: a finger
 * can't hold one while it types another.
 */
const useTouchKeys = (terminal: Terminal | null, rfb: RFB | null) => {
    const [held, setHeld] = useState<Modifier[]>([])
    // The words of a phone's keyboard arrive at once, so they queue up here.
    const queue = useRef(Promise.resolve())

    useEffect(() => {
        if (!terminal && !rfb) setHeld([])
    }, [terminal, rfb])

    const toggle = (modifier: Modifier) =>
        setHeld(current =>
            current.includes(modifier)
                ? current.filter(value => value !== modifier)
                : [...current, modifier]
        )

    const press = (key: SpecialKey, also: Modifier[] = []) => {
        const modifiers = [...held, ...also]

        terminal?.input(
            keySequence(
                key,
                modifiers,
                terminal.modes.applicationCursorKeysMode
            )
        )
        if (rfb) {
            queue.current = queue.current.then(() =>
                pressKeystroke(rfb, specialKeystroke(key), modifiers)
            )
        }
        setHeld([])
    }

    const type = (text: string, also: Modifier[] = []) => {
        const modifiers = [...held, ...also]
        const [first, ...rest] = text.replace(/\r\n?/g, '\n')
        if (!first) return

        // Only the first character is typed with them.
        const others = modifiers.length > 0 ? rest.join('') : text
        const start = modifiers.length > 0 ? first : ''

        terminal?.input(
            characterSequence(start, modifiers) + others.replace(/\n/g, '\r')
        )
        if (rfb) {
            queue.current = queue.current.then(async () => {
                keystrokes(start).forEach(key =>
                    pressKeystroke(rfb, key, modifiers)
                )
                await typeText(rfb, others)
            })
        }
        setHeld([])
    }

    return { held, toggle, press, type }
}

export type TouchKeys = ReturnType<typeof useTouchKeys>

export default useTouchKeys

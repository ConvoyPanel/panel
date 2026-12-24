import type RFB from '@novnc/novnc'

import type { Modifier } from './guest-keys.ts'
import { type Keystroke, keystrokes } from './keystrokes.ts'

/**
 * Long texts are thousands of round-trips, and a guest keyboard buffer will
 * drop what it cannot keep up with, so typing is paced.
 */
const TYPING_DELAY_MS = 8

const modifierKeys: Record<Modifier, { keysym: number; code: string }> = {
    ctrl: { keysym: 0xffe3, code: 'ControlLeft' },
    alt: { keysym: 0xffe9, code: 'AltLeft' },
    shift: { keysym: 0xffe1, code: 'ShiftLeft' },
}

/** Presses and releases one key, with the modifiers down around it. */
export const pressKeystroke = (
    rfb: RFB,
    { keysym, code, shift }: Keystroke,
    modifiers: Modifier[] = []
) => {
    const down = [
        ...new Set<Modifier>([
            ...modifiers,
            ...(shift ? ['shift' as const] : []),
        ]),
    ].map(modifier => modifierKeys[modifier])

    down.forEach(key => rfb.sendKey(key.keysym, key.code, true))
    rfb.sendKey(keysym, code)
    down.reverse().forEach(key => rfb.sendKey(key.keysym, key.code, false))
}

/**
 * Types text as key presses, which reach an installer, GRUB and a login prompt.
 * A clipboard only reaches a desktop with an agent running in it.
 */
export const typeText = async (
    rfb: RFB,
    text: string,
    onProgress?: (done: number) => void
) => {
    for (const [index, key] of keystrokes(text).entries()) {
        pressKeystroke(rfb, key)

        onProgress?.(index + 1)
        await new Promise(resolve => setTimeout(resolve, TYPING_DELAY_MS))
    }
}

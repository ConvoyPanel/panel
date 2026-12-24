/** Held for the next key, then released. */
export type Modifier = 'ctrl' | 'alt' | 'shift'

/** Keys without a character, by `KeyboardEvent.key`, with their X11 keysym. */
const keysyms = {
    Backspace: 0xff08,
    Tab: 0xff09,
    Enter: 0xff0d,
    Escape: 0xff1b,
    Home: 0xff50,
    ArrowLeft: 0xff51,
    ArrowUp: 0xff52,
    ArrowRight: 0xff53,
    ArrowDown: 0xff54,
    PageUp: 0xff55,
    PageDown: 0xff56,
    End: 0xff57,
    Insert: 0xff63,
    F1: 0xffbe,
    F2: 0xffbf,
    F3: 0xffc0,
    F4: 0xffc1,
    F5: 0xffc2,
    F6: 0xffc3,
    F7: 0xffc4,
    F8: 0xffc5,
    F9: 0xffc6,
    F10: 0xffc7,
    F11: 0xffc8,
    F12: 0xffc9,
    Meta: 0xffeb,
    Delete: 0xffff,
}

export type SpecialKey = keyof typeof keysyms

export const isSpecialKey = (key: string): key is SpecialKey => key in keysyms

export const specialKeystroke = (key: SpecialKey) => ({
    keysym: keysyms[key],
    code: key === 'Meta' ? 'MetaLeft' : key,
    shift: false,
})

/** Keys that end in a letter: `ESC [ A`, or `ESC [ 1 ; 5 A` with Ctrl. */
const letterKeys: Partial<Record<SpecialKey, string>> = {
    ArrowUp: 'A',
    ArrowDown: 'B',
    ArrowRight: 'C',
    ArrowLeft: 'D',
    Home: 'H',
    End: 'F',
    F1: 'P',
    F2: 'Q',
    F3: 'R',
    F4: 'S',
}

/** Keys that are a number: `ESC [ 5 ~`, or `ESC [ 5 ; 5 ~` with Ctrl. */
const numberKeys: Partial<Record<SpecialKey, number>> = {
    Insert: 2,
    Delete: 3,
    PageUp: 5,
    PageDown: 6,
    F5: 15,
    F6: 17,
    F7: 18,
    F8: 19,
    F9: 20,
    F10: 21,
    F11: 23,
    F12: 24,
}

const ESC = '\x1b'

/** What a terminal sends for a key without a character. */
export const keySequence = (
    key: SpecialKey,
    modifiers: Modifier[],
    /** The program asked for its own cursor keys, as `less` and `vim` do. */
    isApplicationCursor: boolean
): string => {
    const has = (modifier: Modifier) => modifiers.includes(modifier)
    const modifier =
        1 +
        (has('shift') ? 1 : 0) +
        (has('alt') ? 2 : 0) +
        (has('ctrl') ? 4 : 0)
    const letter = letterKeys[key]
    const number = numberKeys[key]

    if (letter) {
        if (modifier > 1) return `${ESC}[1;${modifier}${letter}`

        // F1 to F4 always start like this.
        return isApplicationCursor || 'PQRS'.includes(letter)
            ? `${ESC}O${letter}`
            : `${ESC}[${letter}`
    }
    if (number) {
        return modifier > 1
            ? `${ESC}[${number};${modifier}~`
            : `${ESC}[${number}~`
    }

    const alt = has('alt') ? ESC : ''
    switch (key) {
        case 'Tab':
            return has('shift') ? `${ESC}[Z` : `${alt}\t`
        case 'Enter':
            return `${alt}\r`
        case 'Backspace':
            return alt + (has('ctrl') ? '\x08' : '\x7f')
        case 'Escape':
            return alt + ESC
        default:
            return ''
    }
}

/** Digits stand for the control characters that phones have no key for, as in xterm. */
const digitControls: Record<string, string> = {
    '2': '\x00',
    '3': '\x1b',
    '4': '\x1c',
    '5': '\x1d',
    '6': '\x1e',
    '7': '\x1f',
    '8': '\x7f',
    '/': '\x1f',
    '?': '\x7f',
    ' ': '\x00',
}

/** What a terminal sends for one character with the held keys. */
export const characterSequence = (
    character: string,
    modifiers: Modifier[]
): string => {
    let value = modifiers.includes('shift')
        ? character.toUpperCase()
        : character

    if (modifiers.includes('ctrl')) {
        value =
            digitControls[character] ??
            (/^[@-_a-z]$/.test(character)
                ? String.fromCharCode(
                      character.toUpperCase().charCodeAt(0) & 31
                  )
                : character)
    }

    return (modifiers.includes('alt') ? ESC : '') + value
}

/** Phones curl quotes and join dashes, which no command means. */
export const plainPunctuation = (text: string) =>
    text
        .replace(/[\u2018\u2019]/g, "'")
        .replace(/[\u201c\u201d]/g, '"')
        .replace(/\u2014/g, '--')
        .replace(/\u2026/g, '...')
        .replace(/\u00a0/g, ' ')

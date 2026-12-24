/** One key press: what it means (X11 keysym) and which physical key it is. */
export interface Keystroke {
    keysym: number
    /** `KeyboardEvent.code`, or null for a character the layout doesn't have. */
    code: string | null
    shift: boolean
}

/**
 * The US layout, as the characters each key gives without and with Shift. A
 * guest sees key positions, not characters: QEMU turns a keysym into its key
 * and presses nothing else, so `A` sent alone arrives as `a`.
 */
const usLayout: [code: string, characters: string][] = [
    ['Backquote', '`~'],
    ['Digit1', '1!'],
    ['Digit2', '2@'],
    ['Digit3', '3#'],
    ['Digit4', '4$'],
    ['Digit5', '5%'],
    ['Digit6', '6^'],
    ['Digit7', '7&'],
    ['Digit8', '8*'],
    ['Digit9', '9('],
    ['Digit0', '0)'],
    ['Minus', '-_'],
    ['Equal', '=+'],
    ['BracketLeft', '[{'],
    ['BracketRight', ']}'],
    ['Backslash', '\\|'],
    ['Semicolon', ';:'],
    ['Quote', '\'"'],
    ['Comma', ',<'],
    ['Period', '.>'],
    ['Slash', '/?'],
    ['Space', ' '],
    ...[...'abcdefghijklmnopqrstuvwxyz'].map((letter): [string, string] => [
        `Key${letter.toUpperCase()}`,
        letter + letter.toUpperCase(),
    ]),
]

const keys = new Map(
    usLayout.flatMap(([code, characters]) =>
        [...characters].map(
            (character, index) =>
                [character, { code, shift: index === 1 }] as const
        )
    )
)

const keystroke = (character: string): Keystroke => {
    if (character === '\n') {
        return { keysym: 0xff0d, code: 'Enter', shift: false }
    }
    if (character === '\t') {
        return { keysym: 0xff09, code: 'Tab', shift: false }
    }

    const point = character.codePointAt(0) ?? 0
    const key = keys.get(character)

    return {
        // Latin-1 maps onto keysyms one to one; everything above it uses the
        // Unicode keysym range.
        keysym: point < 0x100 ? point : 0x01000000 + point,
        code: key?.code ?? null,
        shift: key?.shift ?? false,
    }
}

/** The key presses that type `text`. */
export const keystrokes = (text: string): Keystroke[] =>
    [...text.replace(/\r\n?/g, '\n')].map(keystroke)

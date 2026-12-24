import { Terminal } from '@xterm/xterm'
import '@xterm/xterm/css/xterm.css'
import { type RefObject, useCallback, useEffect, useState } from 'react'

/** What a serial line's terminal is until somebody tells the guest otherwise. */
const SERIAL_SIZE = { cols: 80, rows: 24 }
const FILL_FONT_SIZE = 14
const MIN_FONT_SIZE = 5
/**
 * On a phone, parts of a pixel are several of its own, and 80 columns need them
 * all. On its side with the keyboard open it shows a few lines at `minimum`.
 */
const TOUCH_LETTERS = { minimum: 8, step: 0.25 }
const LETTERS = { minimum: 0, step: 1 }
const MAX_FONT_SIZE = 28

/**
 * The serial console's terminal.
 *
 * A serial line can't carry a window's size, so the guest believes in 80
 * columns and 24 lines whatever the window is, and a terminal of another size
 * draws long commands over themselves. The terminal keeps the guest's size and
 * scales its letters to the window. `fill` picks the size that fits the window
 * at a normal letter size; the guest has to be told with `stty` as well.
 */
const useTerminal = (
    target: RefObject<HTMLDivElement | null>,
    isUsed: boolean,
    /** Its keys come from a field of our own, so it never has the focus. */
    isTouch: boolean
) => {
    const [terminal, setTerminal] = useState<Terminal | null>(null)
    const [isFilled, setIsFilled] = useState(false)
    const letters = isTouch ? TOUCH_LETTERS : LETTERS

    useEffect(() => {
        const element = target.current
        if (!isUsed || !element) return

        const next = new Terminal({
            ...SERIAL_SIZE,
            cursorBlink: true,
            // Without this the cursor is drawn only while focused, so a
            // terminal you have not clicked yet looks switched off.
            cursorInactiveStyle: isTouch ? 'block' : 'outline',
            convertEol: true,
            fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace',
            theme: { background: '#09090b' },
        })
        next.open(element)
        if (isTouch && next.textarea) {
            next.textarea.disabled = true
            // xterm draws no cursor before its first focus, which never comes
            // here. Selecting the normal screen, already shown, draws it too.
            next.write('\x1b[?47l')
        }
        const scale = () => {
            scaleLetters(next, element, letters)
            followCursor(next, element)
        }
        scale()
        next.onCursorMove(() => followCursor(next, element))
        // Typing should work the moment the console opens; having to click a
        // black rectangle first reads as a dead page.
        next.focus()

        const resize = new ResizeObserver(scale)
        resize.observe(element)
        setTerminal(next)

        return () => {
            resize.disconnect()
            next.dispose()
            setTerminal(null)
            setIsFilled(false)
        }
    }, [target, isUsed, isTouch, letters])

    const resizeTo = useCallback(
        (size: { cols: number; rows: number }, filled: boolean) => {
            if (!terminal || !target.current) return null

            terminal.resize(size.cols, size.rows)
            scaleLetters(terminal, target.current, letters)
            setIsFilled(filled)

            return size
        },
        [terminal, target, letters]
    )

    /** The size it has now, for the guest's `stty`. */
    const fill = useCallback(() => {
        const element = target.current
        if (!terminal || !element) return null

        const cell = cellSize(terminal, element)
        if (!cell) return null

        return resizeTo(
            {
                cols: Math.max(
                    20,
                    Math.floor(
                        element.clientWidth / (cell.width * FILL_FONT_SIZE)
                    )
                ),
                rows: Math.max(
                    5,
                    Math.floor(
                        element.clientHeight / (cell.height * FILL_FONT_SIZE)
                    )
                ),
            },
            true
        )
    }, [terminal, target, resizeTo])

    const reset = useCallback(() => resizeTo(SERIAL_SIZE, false), [resizeTo])

    return { terminal, isFilled, fill, reset }
}

/** A character cell's size per pixel of letter size. */
const cellSize = (terminal: Terminal, element: HTMLElement) => {
    const screen = element.querySelector<HTMLElement>('.xterm-screen')
    const size = terminal.options.fontSize ?? FILL_FONT_SIZE
    if (!screen?.clientWidth || !screen.clientHeight) return null

    return {
        width: screen.clientWidth / terminal.cols / size,
        height: screen.clientHeight / terminal.rows / size,
    }
}

/**
 * The largest letters at which the whole terminal fits its container. With
 * `minimum`, letters that would be smaller only fit its width.
 */
const scaleLetters = (
    terminal: Terminal,
    element: HTMLElement,
    { minimum, step }: typeof LETTERS
) => {
    const cell = cellSize(terminal, element)
    if (!cell) return

    const fitsHeight = element.clientHeight / (terminal.rows * cell.height)
    const largest = Math.min(
        MAX_FONT_SIZE,
        element.clientWidth / (terminal.cols * cell.width),
        Math.max(minimum, fitsHeight)
    )
    let size = Math.floor(largest / step) * step
    const apply = () => {
        size = Math.max(MIN_FONT_SIZE, size)
        terminal.options.fontSize = size
    }
    apply()

    // Cells are whole pixels high, so the measurement above can be one off.
    const screen = element.querySelector<HTMLElement>('.xterm-screen')
    while (
        screen &&
        size > MIN_FONT_SIZE &&
        (screen.clientWidth > element.clientWidth ||
            (size > minimum && screen.clientHeight > element.clientHeight))
    ) {
        size -= step
        apply()
    }
}

/** Shows the line with the cursor when the terminal is higher than its container. */
const followCursor = (terminal: Terminal, element: HTMLElement) => {
    const screen = element.querySelector<HTMLElement>('.xterm-screen')
    if (!screen) return

    const lineHeight = screen.clientHeight / terminal.rows
    const line = (terminal.buffer.active.cursorY + 1) * lineHeight
    element.scrollTop =
        screen.clientHeight > element.clientHeight
            ? line - element.clientHeight
            : 0
}

export default useTerminal

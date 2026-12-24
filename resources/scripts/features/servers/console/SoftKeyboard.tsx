import { useLingui } from '@lingui/react/macro'
import {
    type KeyboardEvent,
    type RefObject,
    useEffect,
    useEffectEvent,
    useRef,
} from 'react'

import { type Modifier, isSpecialKey, plainPunctuation } from './guest-keys.ts'
import type { TouchKeys } from './use-touch-keys.ts'

/** Always there, so Backspace has something to delete and says so. */
const FILLER = '____'

interface Props {
    field: RefObject<HTMLTextAreaElement | null>
    keys: TouchKeys
    onPaste: (text: string) => void
}

/**
 * The field a phone's keyboard types into, on its way to the guest.
 *
 * What was typed is read from how the field changed rather than from key
 * presses: Android reports those without the key, and words that are swiped,
 * composed or corrected have none.
 */
const SoftKeyboard = ({ field, keys, onPaste }: Props) => {
    const { t } = useLingui()
    const previous = useRef(FILLER)

    const reset = () => {
        previous.current = FILLER
        if (field.current) field.current.value = FILLER
    }

    const read = useEffectEvent((event: InputEvent) => {
        const { value } = event.target as HTMLTextAreaElement
        const before = [...previous.current]
        const after = [...value]
        previous.current = value
        // A word that is still being composed is corrected in the field.
        if (!event.isComposing) reset()

        if (
            !event.isComposing &&
            /^delete(Content|Word|SoftLine|HardLine)/.test(event.inputType)
        ) {
            return keys.press('Backspace')
        }

        const changed = before.findIndex(
            (character, index) => character !== after[index]
        )
        const same = changed === -1 ? before.length : changed
        const text = after.slice(same).join('')
        if (event.inputType === 'insertFromPaste') return onPaste(text)

        before.slice(same).forEach(() => keys.press('Backspace'))
        if (text === '\n') keys.press('Enter')
        else keys.type(plainPunctuation(text))
    })

    useEffect(() => {
        const element = field.current
        if (!element) return

        reset()
        const onInput = (event: Event) => read(event as InputEvent)
        // Safari's last input event of a word comes after this one.
        const onComposed = () => setTimeout(reset)
        // Holding the space bar on an iPhone moves the cursor.
        const onSelect = () => {
            const end = element.value.length
            if (
                document.activeElement === element &&
                element.selectionEnd !== end
            ) {
                element.setSelectionRange(end, end)
            }
        }
        element.addEventListener('input', onInput)
        element.addEventListener('compositionend', onComposed)
        document.addEventListener('selectionchange', onSelect)

        return () => {
            element.removeEventListener('input', onInput)
            element.removeEventListener('compositionend', onComposed)
            document.removeEventListener('selectionchange', onSelect)
        }
    }, [field])

    /** Keys that type nothing, from a keyboard that is connected to a tablet. */
    const onKeyDown = (event: KeyboardEvent) => {
        const { key, ctrlKey, altKey, shiftKey, metaKey } = event
        // Android's own keyboard, whose key is read from the field.
        if (event.nativeEvent.isComposing || event.keyCode === 229) return

        if (isSpecialKey(key) && key !== 'Meta') {
            const isPlain = !ctrlKey && !altKey && !shiftKey
            if (isPlain && (key === 'Enter' || key === 'Backspace')) return

            event.preventDefault()
            const modifiers: Modifier[] = [
                ...(ctrlKey ? ['ctrl' as const] : []),
                ...(altKey ? ['alt' as const] : []),
                ...(shiftKey ? ['shift' as const] : []),
            ]
            keys.press(key, modifiers)
        } else if ([...key].length === 1 && ctrlKey && !altKey && !metaKey) {
            event.preventDefault()
            keys.type(key, ['ctrl'])
        }
    }

    return (
        <textarea
            ref={field}
            aria-label={t`Keyboard input`}
            autoCapitalize='none'
            autoComplete='off'
            autoCorrect='off'
            spellCheck={false}
            rows={1}
            onKeyDown={onKeyDown}
            // At the top, where Safari doesn't have to move the page to show
            // it, and with letters it doesn't zoom in on.
            className='pointer-events-none absolute top-0 left-0 size-px resize-none overflow-hidden text-base opacity-0'
        />
    )
}

export default SoftKeyboard

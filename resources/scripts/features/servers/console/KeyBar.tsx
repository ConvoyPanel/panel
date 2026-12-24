import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import {
    IconArrowDown,
    IconArrowLeft,
    IconArrowRight,
    IconArrowUp,
    IconClipboard,
    IconDots,
} from '@tabler/icons-react'
import { type ReactNode, useEffect, useRef, useState } from 'react'

import { Button } from '@/components/ui/Button'

import type { Modifier, SpecialKey } from './guest-keys.ts'
import type { TouchKeys } from './use-touch-keys.ts'

const REPEAT_AFTER_MS = 400
const REPEAT_EVERY_MS = 60

const functionKeys = Array.from(
    { length: 12 },
    (_, index) => `F${index + 1}` as SpecialKey
)

const moreKeys: [key: SpecialKey, label: string][] = [
    ['Home', 'Home'],
    ['End', 'End'],
    ['PageUp', 'PgUp'],
    ['PageDown', 'PgDn'],
    ['Insert', 'Ins'],
    ['Delete', 'Del'],
]

interface KeyProps {
    /** For a key that shows an icon. */
    label?: string
    isPressed?: boolean
    disabled?: boolean
    className?: string
    onClick?: () => void
    children: ReactNode
}

const Key = ({ label, isPressed, className, ...props }: KeyProps) => (
    <Button
        variant='ghost'
        size='sm'
        aria-label={label}
        aria-pressed={isPressed}
        className={cn(
            'h-10 min-w-0 flex-1 bg-zinc-800 px-0 font-mono text-xs text-zinc-100 select-none hover:bg-zinc-800 hover:text-zinc-100 active:bg-zinc-700 [&_svg]:!size-4',
            isPressed &&
                'bg-zinc-100 text-zinc-900 hover:bg-zinc-100 hover:text-zinc-900 active:bg-white',
            className
        )}
        {...props}
    />
)

/** A key that types while it is held, as on a keyboard. */
const RepeatingKey = ({
    onPress,
    ...props
}: Omit<KeyProps, 'onClick' | 'isPressed'> & { onPress: () => void }) => {
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined)
    const press = useRef(onPress)
    press.current = onPress

    const stop = () => clearTimeout(timer.current)
    const repeat = (delay: number) => {
        timer.current = setTimeout(() => {
            press.current()
            repeat(REPEAT_EVERY_MS)
        }, delay)
    }

    useEffect(() => stop, [])

    return (
        <span
            className='flex min-w-0 flex-1 touch-none'
            onPointerDown={() => {
                if (props.disabled) return

                stop()
                press.current()
                repeat(REPEAT_AFTER_MS)
            }}
            onPointerUp={stop}
            onPointerCancel={stop}
            onPointerLeave={stop}
            onContextMenu={event => event.preventDefault()}
            // A screen reader clicks without a pointer.
            onClick={event => {
                if (event.detail === 0 && !props.disabled) press.current()
            }}
        >
            <Key {...props} />
        </span>
    )
}

interface Props {
    keys: TouchKeys
    isDisplay: boolean
    disabled: boolean
    onPaste: () => void
    onCtrlAltDel: () => void
}

/** The keys a phone's keyboard doesn't have, on top of it. */
const KeyBar = ({
    keys,
    isDisplay,
    disabled,
    onPaste,
    onCtrlAltDel,
}: Props) => {
    const { t } = useLingui()
    const [isOpen, setIsOpen] = useState(false)

    const special = (key: SpecialKey, children: ReactNode, label?: string) => (
        <RepeatingKey
            key={key}
            label={label}
            disabled={disabled}
            onPress={() => keys.press(key)}
        >
            {children}
        </RepeatingKey>
    )
    const modifier = (value: Modifier, children: ReactNode) => (
        <Key
            isPressed={keys.held.includes(value)}
            disabled={disabled}
            onClick={() => keys.toggle(value)}
        >
            {children}
        </Key>
    )

    return (
        <div
            role='toolbar'
            aria-label={t`Keys`}
            className='flex shrink-0 flex-col gap-1 border-t border-white/10 bg-zinc-900 p-1'
            // The phone's keyboard stays open while its field has the focus.
            onMouseDown={event => event.preventDefault()}
        >
            {isOpen && (
                <div className='flex flex-col gap-1'>
                    <div className='short:grid-cols-12 grid grid-cols-6 gap-1'>
                        {functionKeys.map(key => special(key, key))}
                    </div>
                    <div className='flex gap-1'>
                        {moreKeys.map(([key, label]) => special(key, label))}
                        {!isDisplay && modifier('shift', 'Shift')}
                    </div>
                    {isDisplay && (
                        <div className='flex gap-1'>
                            {modifier('shift', 'Shift')}
                            {special('Meta', 'Super')}
                            <Key disabled={disabled} onClick={onCtrlAltDel}>
                                Ctrl+Alt+Del
                            </Key>
                        </div>
                    )}
                </div>
            )}
            <div className='flex gap-1'>
                {special('Escape', 'Esc')}
                {special('Tab', 'Tab')}
                {modifier('ctrl', 'Ctrl')}
                {modifier('alt', 'Alt')}
                {special('ArrowLeft', <IconArrowLeft />, t`Left`)}
                {special(
                    'ArrowUp',
                    <IconArrowUp />,
                    t({ message: 'Up', context: 'arrow key' })
                )}
                {special(
                    'ArrowDown',
                    <IconArrowDown />,
                    t({ message: 'Down', context: 'arrow key' })
                )}
                {special('ArrowRight', <IconArrowRight />, t`Right`)}
                <Key
                    label={t`Paste text`}
                    disabled={disabled}
                    onClick={onPaste}
                >
                    <IconClipboard />
                </Key>
                <Key
                    label={t`More keys`}
                    isPressed={isOpen}
                    onClick={() => setIsOpen(open => !open)}
                >
                    <IconDots />
                </Key>
            </div>
        </div>
    )
}

export default KeyBar

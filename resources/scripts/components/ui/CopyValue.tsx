import useClipboard from '@/hooks/use-clipboard.ts'
import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { IconCheck, IconCopy } from '@tabler/icons-react'
import { KeyboardEvent, ReactNode } from 'react'

import { fieldSurface } from '@/components/ui/Field/field-styles.ts'

interface Props {
    /** Names the value in the accessible label, e.g. `UUID`. */
    label: string
    /** What lands on the clipboard. */
    value: string
    className?: string
    /** Rendered in place of `value` when the display form differs from it. */
    children?: ReactNode
    /**
     * `inline` (default): the value itself is the control, for identifiers in
     * a dense list. `field`: a read-only value field with a copy button inside
     * its trailing edge, for a value that is the point of the card (an
     * address, a token, an install command).
     */
    variant?: 'inline' | 'field'
}

const iconSwap =
    'col-start-1 row-start-1 size-3.5 transition-[opacity,scale,filter] duration-[180ms] ease-[cubic-bezier(0.23,1,0.32,1)] motion-reduce:transition-none'

interface CopyButtonProps {
    /** What lands on the clipboard. */
    value: string
    /** Names the value in the accessible label: `Copy {label}`. */
    label: string
    /**
     * `outline` is the white button with the ring, for a gray surface such as
     * a code block. `tray` is a gray button with no ring, for inside a white
     * value field. `ghost` has no surface until hovered, for the end of a row
     * in a white card (the overview's addresses).
     */
    tone?: 'outline' | 'tray' | 'ghost'
    className?: string
}

/**
 * A 28px copy button. On copy the icon swaps to a tick with a scale and blur
 * (Motion board, "Copy feedback"), which is the confirmation: no toast. Inside
 * a 36px field it sits 4px from the top, right and bottom edges.
 */
const CopyButton = ({
    value,
    label,
    tone = 'outline',
    className,
}: CopyButtonProps) => {
    const { t } = useLingui()
    const { copy, copied } = useClipboard({ timeout: 1400 })

    return (
        <button
            type={'button'}
            aria-label={t`Copy ${label}`}
            onClick={() => copy(value)}
            className={cn(
                'rounded-tile text-muted-foreground relative grid size-7 shrink-0 place-items-center outline-none',
                'transition-[background-color,box-shadow,scale] duration-150 ease-out motion-safe:active:scale-[0.97] motion-reduce:transition-none',
                'hover:text-foreground focus-visible:shadow-focus',
                tone === 'outline' &&
                    'bg-card shadow-card hover:bg-hover dark:bg-hover',
                tone === 'tray' && 'bg-tray hover:bg-hover',
                tone === 'ghost' && 'hover:bg-hover',
                className
            )}
        >
            <IconCopy
                aria-hidden
                className={cn(
                    iconSwap,
                    copied && 'scale-50 opacity-0 blur-[3px]'
                )}
            />
            <IconCheck
                aria-hidden
                stroke={2.4}
                className={cn(
                    iconSwap,
                    'text-success-text',
                    !copied && 'scale-50 opacity-0 blur-[3px]'
                )}
            />
            <span className={'sr-only'} aria-live={'polite'}>
                {copied ? t`Copied` : ''}
            </span>
        </button>
    )
}

/**
 * A value you can copy.
 *
 * Inline, the value itself is the control: no adjacent icon button. A copy
 * icon beside every UUID, MAC and address doubles the number of things in a
 * dense list without saying anything the hover state doesn't, and the values
 * these wrap are all things you copy rather than read. Copied, a tick shows
 * after it for a moment. Its text can still be selected, on its own or with
 * what is around it.
 *
 * As a `field`, it is a read-only value field (radius 10, the field-group
 * radius) with a `CopyButton` 4px inside its trailing edge (Components board,
 * "Address").
 */
const CopyValue = ({
    label,
    value,
    className,
    children,
    variant = 'inline',
}: Props) => {
    const { t } = useLingui()
    const { copy, copied } = useClipboard({ timeout: 1400 })

    if (variant === 'field') {
        return (
            <div
                data-slot={'copy-value'}
                className={cn(
                    fieldSurface,
                    'rounded-menu flex h-9 w-full min-w-0 items-center gap-2 pr-1 pl-3',
                    className
                )}
            >
                <span
                    className={
                        'text-foreground min-w-0 flex-1 truncate tabular-nums'
                    }
                >
                    {children ?? value}
                </span>
                <CopyButton value={value} label={label} tone={'tray'} />
            </div>
        )
    }

    const handleKeyDown = (event: KeyboardEvent) => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault()
            copy(value)
        }
    }

    return (
        <span
            role={'button'}
            tabIndex={0}
            aria-label={t`Click to copy ${label} ${value}`}
            onClick={() => {
                // Selecting part of it ends in a click too.
                if (!window.getSelection()?.toString()) copy(value)
            }}
            onKeyDown={handleKeyDown}
            className={cn(
                'hover:decoration-edge focus-visible:shadow-focus cursor-pointer rounded-sm tabular-nums outline-none select-text hover:underline hover:underline-offset-4',
                'relative transition-colors duration-150 motion-reduce:transition-none',
                copied && 'text-success-text',
                className
            )}
        >
            {children ?? value}
            {copied && (
                <IconCheck
                    aria-hidden
                    stroke={2.4}
                    className={
                        'motion-safe:animate-in motion-safe:zoom-in-50 absolute top-1/2 left-full ml-1 size-3.5 -translate-y-1/2'
                    }
                />
            )}
            <span className={'sr-only select-none'} aria-live={'polite'}>
                {copied ? t`Copied` : ''}
            </span>
        </span>
    )
}

export { CopyButton }
export default CopyValue

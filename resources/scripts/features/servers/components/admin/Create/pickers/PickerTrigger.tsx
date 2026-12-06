import { cn } from '@/utils'
import { IconSelector } from '@tabler/icons-react'
import { ButtonHTMLAttributes, ReactNode, forwardRef } from 'react'

import {
    fieldFocus,
    fieldInvalid,
    fieldSurface,
    fieldTransition,
} from '@/components/ui/Field/field-styles.ts'

interface Props extends Omit<ButtonHTMLAttributes<HTMLButtonElement>, 'title'> {
    /** What is picked, drawn: an avatar, a node glyph, an image's mark. */
    mark?: ReactNode
    /** The pick's name; the placeholder shows while there is none. */
    title?: ReactNode
    placeholder?: ReactNode
    /**
     * A second line under the name (a preset's resources, an image's
     * description). Given, the trigger is the two-line one, name in 500. It
     * stays 56px (two 20px lines and 8px in) while empty, so picking doesn't
     * move what is under it.
     */
    summary?: ReactNode
}

/**
 * The closed state of a picker (Pickers and Components boards): the field's
 * surface, the mark of what it picks, the name, an optional summary line and
 * the selector chevron. Open, it keeps the focus ring, like a select.
 *
 * Render it through a popover trigger so the open state and the aria wiring
 * land on it: `<PopoverTrigger render={<PickerTrigger … />} />`.
 */
const PickerTrigger = forwardRef<HTMLButtonElement, Props>(
    ({ mark, title, placeholder, summary, className, type, ...props }, ref) => {
        const twoLine = summary != null && summary !== false

        return (
            <button
                ref={ref}
                type={type ?? 'button'}
                data-slot={'picker-trigger'}
                className={cn(
                    fieldSurface,
                    fieldFocus,
                    fieldInvalid,
                    fieldTransition,
                    'flex w-full min-w-0 cursor-default items-center pr-2.5 text-left text-sm tabular-nums outline-none',
                    twoLine ? 'min-h-14 gap-2.5 py-2' : 'h-9 gap-2',
                    mark ? 'pl-2' : 'pl-3',
                    'data-popup-open:shadow-focus',
                    'disabled:bg-field-off disabled:text-faint dark:disabled:bg-field-off disabled:cursor-not-allowed disabled:shadow-[inset_0_0_0_1px_var(--hairline)]',
                    className
                )}
                {...props}
            >
                {mark}
                <span className={'flex min-w-0 flex-1 flex-col'}>
                    <span
                        className={cn(
                            'truncate',
                            title == null
                                ? 'text-faint'
                                : twoLine
                                  ? 'text-foreground font-medium'
                                  : 'text-foreground'
                        )}
                    >
                        {title ?? placeholder}
                    </span>
                    {twoLine && (
                        <span
                            className={
                                'text-hint text-muted-foreground truncate'
                            }
                        >
                            {summary}
                        </span>
                    )}
                </span>
                <IconSelector
                    aria-hidden
                    className={'text-faint size-3.5 shrink-0'}
                    stroke={2}
                />
            </button>
        )
    }
)
PickerTrigger.displayName = 'PickerTrigger'

export default PickerTrigger

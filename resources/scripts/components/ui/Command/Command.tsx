import { cn } from '@/utils'
import { useMergedRefs } from '@base-ui/utils/useMergedRefs'
import { plural } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import { useDebouncedValue } from '@mantine/hooks'
import { Command as CommandPrimitive } from 'cmdk'
import {
    ComponentPropsWithoutRef,
    ElementRef,
    forwardRef,
    useState,
} from 'react'

import { ActiveRowProvider, useActiveRow } from './active-row.ts'

interface CommandProps extends ComponentPropsWithoutRef<
    typeof CommandPrimitive
> {
    /** The highlighted row, for a list that decides that itself. */
    value?: string
    /** How many results there are in all, for a list that loads in pages. */
    total?: number
}

/**
 * No surface of its own: it sits in a glass popover or the command bar and
 * lets that show through. The first row is highlighted whenever none is, and
 * a screen reader hears how many results a search has.
 */
const Command = forwardRef<ElementRef<typeof CommandPrimitive>, CommandProps>(
    (
        {
            className,
            children,
            defaultValue,
            value: controlled,
            onValueChange,
            total,
            ...props
        },
        ref
    ) => {
        const { t } = useLingui()
        const [root, setRoot] = useState<HTMLElement | null>(null)
        const mergedRef = useMergedRefs(ref, setRoot)
        const { value, setValue, activeId, results } = useActiveRow(root)
        // cmdk has moved the highlight by the time it reports it, and only
        // puts it back for another value. It trims a value, so a space is one.
        const [isRetold, setIsRetold] = useState(false)

        const count =
            typeof results === 'number' ? Math.max(total ?? 0, results) : 0
        const announcement =
            typeof results === 'number'
                ? t`${plural(count, { one: '# result', other: '# results' })}`
                : (results ?? '')
        // Not for every letter.
        const [announced] = useDebouncedValue(announcement, 600)

        return (
            <ActiveRowProvider value={activeId}>
                <CommandPrimitive
                    ref={mergedRef}
                    data-slot={'command'}
                    value={
                        controlled === undefined
                            ? (value ?? defaultValue ?? '')
                            : controlled + (isRetold ? ' ' : '')
                    }
                    onValueChange={next => {
                        if (controlled === undefined) setValue(next)
                        else setIsRetold(current => !current)
                        onValueChange?.(next)
                    }}
                    className={cn(
                        'text-popover-foreground flex size-full min-h-0 flex-col overflow-hidden',
                        className
                    )}
                    {...props}
                >
                    {children}
                    <span role={'status'} className={'sr-only'}>
                        {announced}
                    </span>
                </CommandPrimitive>
            </ActiveRowProvider>
        )
    }
)
Command.displayName = CommandPrimitive.displayName

export default Command

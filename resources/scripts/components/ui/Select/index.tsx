import { cn } from '@/utils'
import { Select as SelectPrimitive } from '@base-ui/react/select'
import {
    IconCheck,
    IconChevronDown,
    IconChevronUp,
    IconSelector,
} from '@tabler/icons-react'
import type { ComponentProps } from 'react'

import { useOverlayBack } from '@/lib/overlay-back.ts'

import {
    OverlayPresence,
    RootOpenProvider,
    useTrackedOpen,
} from '@/components/ui/Dialog/held-content.tsx'
import {
    fieldFocus,
    fieldInvalid,
    fieldSurface,
    fieldTransition,
} from '@/components/ui/Field/field-styles.ts'

/**
 * Base UI's root, reporting whether it is open. It has no imperative close
 * like the other roots, so its open state is kept here for Back to clear.
 */
const Select = <Value, Multiple extends boolean | undefined = false>({
    onOpenChange,
    ...props
}: SelectPrimitive.Root.Props<Value, Multiple>) => {
    const [open, track, setOpen] = useTrackedOpen(props, onOpenChange)

    useOverlayBack(open, () => setOpen(false))

    return (
        <RootOpenProvider value={open}>
            <SelectPrimitive.Root {...props} open={open} onOpenChange={track} />
        </RootOpenProvider>
    )
}

const SelectGroup = ({ className, ...props }: SelectPrimitive.Group.Props) => (
    <SelectPrimitive.Group
        data-slot='select-group'
        className={cn('scroll-my-1 p-1', className)}
        {...props}
    />
)

const SelectValue = ({ className, ...props }: SelectPrimitive.Value.Props) => (
    <SelectPrimitive.Value
        data-slot='select-value'
        className={cn('flex flex-1 text-left', className)}
        {...props}
    />
)

/**
 * The 36px field that opens a list: the same surface as `Input` (white, the
 * ring, focus and invalid rings, the off state), 12px in and 10px before the
 * chevron. `sm` is the 28px trigger that sits in a tray.
 */
const SelectTrigger = ({
    className,
    size = 'default',
    children,
    ...props
}: SelectPrimitive.Trigger.Props & {
    size?: 'sm' | 'default'
}) => (
    <SelectPrimitive.Trigger
        data-slot='select-trigger'
        data-size={size}
        className={cn(
            fieldSurface,
            fieldFocus,
            fieldInvalid,
            fieldTransition,
            'flex w-fit items-center justify-between gap-2 pr-2.5 pl-3 text-sm whitespace-nowrap tabular-nums select-none',
            'data-placeholder:text-faint data-popup-open:shadow-focus',
            // Base UI renders the trigger as a <button>, but the off state is
            // signaled with data-disabled; match both.
            'data-disabled:bg-field-off data-disabled:text-faint dark:data-disabled:bg-field-off data-disabled:cursor-not-allowed data-disabled:shadow-[inset_0_0_0_1px_var(--hairline)]',
            // A trigger that shows a two-line value passes `h-auto!`; the
            // minimum height and the 8px padding keep it 36px while empty and
            // 52px with two lines (New server board, "Preset").
            'data-[size=default]:h-9 data-[size=default]:min-h-9 data-[size=default]:py-2',
            'data-[size=sm]:text-hint data-[size=sm]:h-7 data-[size=sm]:min-h-7 data-[size=sm]:rounded-[7px] data-[size=sm]:py-1 data-[size=sm]:pl-2.5',
            '*:data-[slot=select-value]:line-clamp-1 *:data-[slot=select-value]:flex *:data-[slot=select-value]:items-center *:data-[slot=select-value]:gap-2',
            '[&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*=size-])]:size-4',
            className
        )}
        {...props}
    >
        {children}
        <SelectPrimitive.Icon
            render={
                <IconSelector className='text-faint pointer-events-none size-3.5' />
            }
        />
    </SelectPrimitive.Trigger>
)

type SelectContentProps = SelectPrimitive.Popup.Props &
    Pick<
        SelectPrimitive.Positioner.Props,
        'align' | 'alignOffset' | 'side' | 'sideOffset' | 'alignItemWithTrigger'
    >

const SelectContent = ({
    className,
    children,
    side = 'bottom',
    sideOffset = 4,
    align = 'center',
    alignOffset = 0,
    // nova's default: the popup overlays the trigger with the selected item
    // sitting on top of it, the way a native select behaves. Pass `false` for a
    // menu that drops below the trigger instead.
    alignItemWithTrigger = true,
    ...props
}: SelectContentProps) => (
    <SelectPrimitive.Portal>
        <SelectPrimitive.Positioner
            side={side}
            sideOffset={sideOffset}
            align={align}
            alignOffset={alignOffset}
            alignItemWithTrigger={alignItemWithTrigger}
            className='pointer-events-auto isolate z-[60]'
        >
            <SelectPrimitive.Popup
                data-slot='select-content'
                data-align-trigger={alignItemWithTrigger}
                // Glass, like every menu and popover (Frost board): radius
                // 12, 4px around 32px rows. Over its trigger it only fades:
                // Base UI measures the popup to line its item up with the
                // trigger, and a scale would throw that off.
                className={cn(
                    'glass text-popover-foreground rounded-tray data-[side=bottom]:slide-in-from-top-2 data-[side=left]:slide-in-from-right-2 data-[side=right]:slide-in-from-left-2 data-[side=top]:slide-in-from-bottom-2 data-open:animate-in data-open:fade-in-0 data-open:zoom-in-95 data-closed:animate-out data-closed:fade-out-0 data-closed:zoom-out-95 pointer-events-auto relative isolate z-[60] max-h-[var(--available-height)] w-[var(--anchor-width)] min-w-36 origin-[var(--transform-origin)] overflow-x-hidden overflow-y-auto duration-100 data-[align-trigger=true]:[--tw-enter-scale:1]! data-[align-trigger=true]:[--tw-exit-scale:1]! motion-reduce:animate-none',
                    className
                )}
                {...props}
            >
                <OverlayPresence />
                <SelectScrollUpButton />
                {/* Upstream leaves List unpadded and gets the inset from
                    SelectGroup's `p-1`, but every consumer here puts SelectItems
                    straight into the list, so without this the rows run
                    edge-to-edge and the item's rounded focus ring has nothing to
                    sit inside. SelectGroup keeps its own `p-1` for the grouped
                    case; nothing nests the two today. */}
                <SelectPrimitive.List className={'p-1'}>
                    {children}
                </SelectPrimitive.List>
                <SelectScrollDownButton />
            </SelectPrimitive.Popup>
        </SelectPrimitive.Positioner>
    </SelectPrimitive.Portal>
)

const SelectLabel = ({
    className,
    ...props
}: SelectPrimitive.GroupLabel.Props) => (
    <SelectPrimitive.GroupLabel
        data-slot='select-label'
        className={cn('text-meta text-faint px-2.5 py-1', className)}
        {...props}
    />
)

const SelectItem = ({
    className,
    children,
    ...props
}: SelectPrimitive.Item.Props) => (
    <SelectPrimitive.Item
        data-slot='select-item'
        className={cn(
            'rounded-control text-foreground focus:bg-edge/35 data-highlighted:bg-edge/35 data-disabled:text-faint relative flex min-h-8 w-full cursor-default items-center gap-2 py-1.5 pr-8 pl-2.5 text-sm outline-none select-none data-disabled:pointer-events-none pointer-coarse:min-h-11 [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*=size-])]:size-4 *:[span]:last:flex *:[span]:last:items-center *:[span]:last:gap-2',
            className
        )}
        {...props}
    >
        <SelectPrimitive.ItemText className='flex flex-1 shrink-0 gap-2 whitespace-nowrap'>
            {children}
        </SelectPrimitive.ItemText>
        <SelectPrimitive.ItemIndicator
            render={
                <span className='pointer-events-none absolute right-2.5 flex size-4 items-center justify-center' />
            }
        >
            <IconCheck className='pointer-events-none' />
        </SelectPrimitive.ItemIndicator>
    </SelectPrimitive.Item>
)

const SelectSeparator = ({
    className,
    ...props
}: SelectPrimitive.Separator.Props) => (
    <SelectPrimitive.Separator
        data-slot='select-separator'
        className={cn(
            'bg-hairline pointer-events-none mx-1.5 my-1 h-px',
            className
        )}
        {...props}
    />
)

const SelectScrollUpButton = ({
    className,
    ...props
}: ComponentProps<typeof SelectPrimitive.ScrollUpArrow>) => (
    <SelectPrimitive.ScrollUpArrow
        data-slot='select-scroll-up-button'
        className={cn(
            'bg-popover/90 text-faint top-0 z-10 flex w-full cursor-default items-center justify-center py-1 [&_svg:not([class*=size-])]:size-4',
            className
        )}
        {...props}
    >
        <IconChevronUp />
    </SelectPrimitive.ScrollUpArrow>
)

const SelectScrollDownButton = ({
    className,
    ...props
}: ComponentProps<typeof SelectPrimitive.ScrollDownArrow>) => (
    <SelectPrimitive.ScrollDownArrow
        data-slot='select-scroll-down-button'
        className={cn(
            'bg-popover/90 text-faint bottom-0 z-10 flex w-full cursor-default items-center justify-center py-1 [&_svg:not([class*=size-])]:size-4',
            className
        )}
        {...props}
    >
        <IconChevronDown />
    </SelectPrimitive.ScrollDownArrow>
)

export {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectScrollDownButton,
    SelectScrollUpButton,
    SelectSeparator,
    SelectTrigger,
    SelectValue,
}

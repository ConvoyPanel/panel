import { cn } from '@/utils'
import { Toggle as TogglePrimitive } from '@base-ui/react/toggle'
import { ToggleGroup as ToggleGroupPrimitive } from '@base-ui/react/toggle-group'
import { type VariantProps, cva } from 'class-variance-authority'
import {
    ReactNode,
    createContext,
    useCallback,
    useContext,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

/*
 * One of a few mutually exclusive options, as a segmented control: a
 * segment-gray track 2px around its items, the picked item on a white slab
 * with a ring and a small shadow (Components and Servers boards). The slab is
 * one element that slides to the picked item, 300ms ease-out on transform
 * (Motion board, "Tab indicator"); it also takes the new item's width, since
 * items are as wide as their labels.
 *
 * Sizes set the item height so the control lines up with what sits beside it:
 * `sm` 28px items in a tray or card header, `default` 30px items (a 34px
 * control) beside the toolbar's buttons and search, `lg` 32px items (36px)
 * beside form fields.
 */

const itemVariants = cva(
    'relative z-10 inline-flex shrink-0 items-center justify-center gap-1.5 rounded-tile px-3 text-hint font-medium whitespace-nowrap text-muted-foreground outline-none transition-[color,box-shadow] duration-150 ease-out select-none hover:text-foreground focus-visible:shadow-focus data-disabled:pointer-events-none data-disabled:text-placeholder data-pressed:text-foreground motion-reduce:transition-none pointer-coarse:after:inset-x-0 [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*=size-])]:size-3.5',
    {
        variants: {
            size: {
                sm: 'h-7',
                default: 'h-[30px]',
                lg: 'h-8',
            },
        },
        defaultVariants: { size: 'default' },
    }
)

/** The picked item's look, shared by the sliding slab and the first paint. */
const slab =
    'rounded-tile bg-card shadow-[0_0_0_1px_rgba(0,6,46,0.14),0_1px_2px_rgba(0,0,0,0.08)] dark:bg-hover dark:shadow-[0_0_0_1px_var(--edge),0_1px_2px_rgba(0,0,0,0.4)]'

interface SegmentedContextValue extends VariantProps<typeof itemVariants> {
    register: (value: string, element: HTMLElement | null) => void
    ready: boolean
}

const SegmentedContext = createContext<SegmentedContextValue | null>(null)

export interface SegmentedControlProps<
    V extends string = string,
> extends VariantProps<typeof itemVariants> {
    'value': V
    'onValueChange': (value: V) => void
    'children': ReactNode
    'className'?: string
    'disabled'?: boolean
    'aria-label'?: string
}

const SegmentedControl = <V extends string = string>({
    value,
    onValueChange,
    size = 'default',
    className,
    children,
    disabled,
    ...props
}: SegmentedControlProps<V>) => {
    const items = useRef(new Map<string, HTMLElement>())
    const track = useRef<HTMLDivElement | null>(null)
    const [rect, setRect] = useState<{ left: number; width: number } | null>(
        null
    )
    // The slab lands in place on first paint and only slides after that.
    const [animate, setAnimate] = useState(false)

    const measure = useCallback(() => {
        const element = items.current.get(value)

        setRect(
            element
                ? { left: element.offsetLeft, width: element.offsetWidth }
                : null
        )
    }, [value])

    const register = useCallback(
        (itemValue: string, element: HTMLElement | null) => {
            if (element) items.current.set(itemValue, element)
            else items.current.delete(itemValue)
        },
        []
    )

    useLayoutEffect(() => {
        measure()
    }, [measure])

    // Labels change width when the font arrives or a count changes.
    useLayoutEffect(() => {
        if (!track.current || typeof ResizeObserver === 'undefined') return

        const observer = new ResizeObserver(() => measure())
        observer.observe(track.current)
        items.current.forEach(element => observer.observe(element))

        return () => observer.disconnect()
    }, [measure])

    useLayoutEffect(() => {
        if (!rect || animate) return

        const frame = requestAnimationFrame(() => setAnimate(true))

        return () => cancelAnimationFrame(frame)
    }, [rect, animate])

    return (
        <ToggleGroupPrimitive
            ref={track}
            data-slot={'segmented-control'}
            value={[value]}
            onValueChange={next => {
                // Single choice: a second click on the picked item would empty
                // the group, so it is ignored and one item always stays picked.
                if (next[0] !== undefined) onValueChange(next[0] as V)
            }}
            disabled={disabled}
            className={cn(
                'rounded-control bg-segment relative inline-flex w-fit max-w-full items-center p-0.5',
                className
            )}
            {...props}
        >
            <span
                aria-hidden
                className={cn(
                    slab,
                    'pointer-events-none absolute top-0.5 bottom-0.5 left-0',
                    animate &&
                        'transition-[translate,width] duration-300 ease-[cubic-bezier(0.23,1,0.32,1)] motion-reduce:transition-none',
                    !rect && 'opacity-0'
                )}
                style={
                    rect
                        ? {
                              translate: `${rect.left}px 0`,
                              width: rect.width,
                          }
                        : undefined
                }
            />
            <SegmentedContext.Provider
                value={{ register, size, ready: !!rect }}
            >
                {children}
            </SegmentedContext.Provider>
        </ToggleGroupPrimitive>
    )
}

export interface SegmentedControlItemProps extends TogglePrimitive.Props {
    value: string
    /** A count after the label, e.g. how many servers the filter matches. */
    count?: ReactNode
}

const SegmentedControlItem = ({
    value,
    count,
    className,
    children,
    ...props
}: SegmentedControlItemProps) => {
    const context = useContext(SegmentedContext)

    if (!context) {
        throw new Error(
            'SegmentedControlItem must be used within SegmentedControl'
        )
    }

    return (
        <TogglePrimitive
            ref={element => context.register(value, element)}
            data-slot={'segmented-control-item'}
            value={value}
            className={cn(
                itemVariants({ size: context.size }),
                // Before the slab is measured, the picked item wears it.
                !context.ready &&
                    'data-pressed:bg-card dark:data-pressed:bg-hover data-pressed:shadow-[0_0_0_1px_rgba(0,6,46,0.14),0_1px_2px_rgba(0,0,0,0.08)]',
                className
            )}
            {...props}
        >
            {children}
            {count !== undefined && (
                <span className={'text-faint font-normal tabular-nums'}>
                    {count}
                </span>
            )}
        </TogglePrimitive>
    )
}

export { SegmentedControl, SegmentedControlItem }

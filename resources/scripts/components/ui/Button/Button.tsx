import useDelayedLoading from '@/hooks/use-delayed-loading.ts'
import { cn } from '@/utils'
import { Slot } from '@radix-ui/react-slot'
import type { VariantProps } from 'class-variance-authority'
import {
    ButtonHTMLAttributes,
    Children,
    MouseEvent,
    ReactElement,
    ReactNode,
    cloneElement,
    forwardRef,
    isValidElement,
} from 'react'

import Spinner from '@/components/ui/Spinner.tsx'

import buttonVariants from './Button.variants.ts'

export interface ButtonProps
    extends
        ButtonHTMLAttributes<HTMLButtonElement>,
        VariantProps<typeof buttonVariants> {
    icon?: ReactNode
    loading?: boolean
    /**
     * What the button says while `loading`, e.g. `Restarting` on `Restart`.
     * The label swaps in place (200ms, the Motion board's "action to state")
     * instead of a spinner appearing beside the old one, and the button keeps
     * its colors while it is busy.
     */
    pendingLabel?: ReactNode
    /**
     * With a `pendingLabel`, the button is as wide as the longer of its two
     * labels so it never resizes mid-swap. `false` sizes it to the label it
     * shows, for a row where the resting width matters more (the server
     * overview's Restart and Shut down).
     */
    holdWidth?: boolean
    asChild?: boolean
}

/**
 * Whether the content opens with an icon, which earns the button its tighter
 * leading padding. Text nodes are invisible to CSS `:first-child`, so a
 * trailing icon after bare text would match a selector as well; this has to be
 * decided from the children instead.
 */
const startsWithIcon = (children: ReactNode) => {
    const nodes = Children.toArray(children)
    const [first] = nodes

    return (
        nodes.length > 1 &&
        isValidElement(first) &&
        (typeof first.type !== 'string' || first.type === 'svg')
    )
}

const swap =
    'col-start-1 row-start-1 inline-flex items-center justify-center gap-[inherit] transition-[opacity,translate,filter] duration-200 ease-[cubic-bezier(0.23,1,0.32,1)] motion-reduce:transition-none'

const Button = forwardRef<HTMLButtonElement, ButtonProps>(
    (
        {
            className,
            variant,
            size,
            icon,
            disabled,
            loading,
            pendingLabel,
            holdWidth = true,
            asChild = false,
            children,
            ...props
        },
        ref
    ) => {
        const Comp = asChild ? Slot : 'button'

        // Pass `loading` plainly from the call site; the timing lives here.
        // A spinner that comes and goes within a couple hundred milliseconds
        // reads as a glitch, so it is withheld until the work proves slow and
        // then held briefly so it cannot flash. Clicks are blocked by the raw
        // flag, not this one, so the press can never fire twice while the
        // spinner is being withheld.
        const showSpinner = useDelayedLoading(!!loading)
        const swaps = pendingLabel !== undefined && !asChild
        // In place of the button's icon, or else over its label: the button
        // keeps its width and nothing beside it moves.
        const covers = showSpinner && !swaps && !icon
        const adornment = covers ? (
            <span
                data-slot={'button-spinner'}
                className={'absolute inset-0 grid place-items-center'}
            >
                <Spinner className={'size-4'} />
            </span>
        ) : showSpinner && !swaps ? (
            <Spinner />
        ) : (
            icon
        )

        const innerChildren =
            asChild && isValidElement<{ children?: ReactNode }>(children)
                ? children.props.children
                : children
        const iconStart = !!icon || startsWithIcon(innerChildren)

        // Busy, the button keeps the focus and does nothing. `disabled` would
        // drop focus to the page, where it stays when the save is refused.
        // Clicking it is also how Enter submits a form, so this stops that.
        const onClickCapture = (event: MouseEvent<HTMLButtonElement>) => {
            if (loading) {
                event.preventDefault()
                event.stopPropagation()

                return
            }

            props.onClickCapture?.(event)
        }

        /*
         * Under `asChild` the adornment has to go *inside* the child, not
         * beside it. Slot runs `React.Children.only`, so handing it
         * `{adornment}{children}` is two children even when the adornment is
         * undefined -- an array, not an element -- and every `<Button asChild>`
         * in the app threw "expected to receive a single React element child"
         * before it could render. Cloning keeps the icon and the spinner
         * working on a link the way they work on a button.
         */
        const content =
            asChild && isValidElement<{ children?: ReactNode }>(children) ? (
                cloneElement(
                    children as ReactElement<{ children?: ReactNode }>,
                    undefined,
                    <>
                        {adornment}
                        {children.props.children}
                    </>
                )
            ) : swaps ? (
                // Both labels share one grid cell, so the button is as wide as
                // the longer of the two and never resizes mid-swap. Without
                // `holdWidth` the hidden one is taken out of flow instead.
                <span className={'grid gap-[inherit]'}>
                    <span
                        aria-hidden={showSpinner || undefined}
                        className={cn(
                            swap,
                            showSpinner &&
                                '-translate-y-2.5 opacity-0 blur-[4px]',
                            showSpinner && !holdWidth && 'absolute inset-0'
                        )}
                    >
                        {adornment}
                        {children}
                    </span>
                    <span
                        aria-hidden={!showSpinner || undefined}
                        className={cn(
                            swap,
                            !showSpinner &&
                                'translate-y-2.5 opacity-0 blur-[4px]',
                            !showSpinner && !holdWidth && 'absolute inset-0'
                        )}
                    >
                        <Spinner className={'size-3.5'} />
                        {pendingLabel}
                    </span>
                </span>
            ) : (
                <>
                    {adornment}
                    {children}
                </>
            )

        return (
            <Comp
                // The tray keys its 28px sizing off `[data-slot]` (Card/tray.ts,
                // CardFooter, CardAction): without this those selectors compile
                // and then match nothing, which is silent rather than loud.
                data-slot={'button'}
                data-icon-start={iconStart || undefined}
                aria-busy={loading || undefined}
                aria-disabled={loading || undefined}
                data-covered={covers || undefined}
                className={cn(
                    buttonVariants({ variant, size }),
                    swaps && 'overflow-x-clip',
                    className
                )}
                disabled={disabled}
                ref={ref}
                {...props}
                onClickCapture={onClickCapture}
            >
                {content}
            </Comp>
        )
    }
)
Button.displayName = 'Button'

export default Button

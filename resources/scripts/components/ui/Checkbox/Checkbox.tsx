import { cn } from '@/utils'
import { Checkbox as CheckboxPrimitive } from '@base-ui/react/checkbox'
import { IconCheck, IconMinus } from '@tabler/icons-react'

export interface CheckboxProps extends CheckboxPrimitive.Root.Props {}

/**
 * 16px, radius 5 (Components board): white with a 28% inset ring, ink with a
 * white tick once checked.
 *
 * Base UI renders these controls as a `span`, not a native input or button,
 * so the `disabled` attribute never lands on the DOM and every `disabled:`
 * variant silently compiles to a rule that cannot match -- a disabled control
 * looked exactly like a live one. Base UI signals the state with
 * `data-disabled` instead; that is what to style.
 */
const Checkbox = ({ className, ...props }: CheckboxProps) => (
    <CheckboxPrimitive.Root
        data-slot='checkbox'
        className={cn(
            'peer bg-background dark:bg-input/30 relative flex size-4 shrink-0 items-center justify-center rounded-[5px] shadow-[inset_0_0_0_1px_rgba(0,6,46,0.28)] outline-none dark:not-focus-visible:shadow-[inset_0_0_0_1px_rgba(255,255,255,0.4)]',
            'transition-[background-color,box-shadow] duration-150 ease-out motion-reduce:transition-none',
            // Only while empty: a filled one would go gray and look disabled.
            'hover:data-unchecked:not-data-disabled:bg-hover dark:hover:data-unchecked:not-data-disabled:bg-input/50',
            // A 16px box is a small target; the pseudo-element widens it.
            'after:absolute after:-inset-x-3 after:-inset-y-2 pointer-coarse:after:-inset-3.5',
            'focus-visible:shadow-focus',
            'aria-invalid:shadow-[inset_0_0_0_1px_var(--danger),0_0_0_3px_color-mix(in_srgb,var(--danger)_12%,transparent)]',
            'data-checked:bg-primary data-checked:text-primary-foreground dark:data-checked:bg-primary hover:data-checked:bg-primary/88 dark:hover:data-checked:bg-primary/88 data-checked:not-focus-visible:shadow-none',
            'data-indeterminate:bg-primary data-indeterminate:text-primary-foreground dark:data-indeterminate:bg-primary hover:data-indeterminate:bg-primary/88 dark:hover:data-indeterminate:bg-primary/88 data-indeterminate:not-focus-visible:shadow-none',
            'data-disabled:cursor-not-allowed data-disabled:opacity-50',
            className
        )}
        {...props}
    >
        <CheckboxPrimitive.Indicator
            data-slot='checkbox-indicator'
            className='grid place-content-center text-current transition-none [&>svg]:size-[11px]'
        >
            {props.indeterminate ? (
                <IconMinus stroke={3} />
            ) : (
                <IconCheck stroke={3} />
            )}
        </CheckboxPrimitive.Indicator>
    </CheckboxPrimitive.Root>
)

/**
 * The checkbox's look with no control in it, for a row that is itself what gets
 * checked, such as an option in a picker. The row says its own state.
 */
export const CheckboxMark = ({ checked }: { checked: boolean | 'mixed' }) => (
    <span
        aria-hidden
        className={cn(
            'grid size-4 shrink-0 place-items-center rounded-[5px] [&>svg]:size-[11px]',
            checked
                ? 'bg-primary text-primary-foreground'
                : 'bg-background dark:bg-input/30 shadow-[inset_0_0_0_1px_rgba(0,6,46,0.28)] dark:shadow-[inset_0_0_0_1px_rgba(255,255,255,0.4)]'
        )}
    >
        {checked === 'mixed' ? (
            <IconMinus stroke={3} />
        ) : checked ? (
            <IconCheck stroke={3} />
        ) : null}
    </span>
)

export default Checkbox

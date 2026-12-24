import { cn } from '@/utils'
import { Radio as RadioPrimitive } from '@base-ui/react/radio'

export interface RadioGroupItemProps extends RadioPrimitive.Root.Props {}

/**
 * The round sibling of Checkbox: 16px, white with a 28% inset ring, ink with a
 * white 6px dot once picked, the same focus ring and the same widened target.
 *
 * Base UI state attributes, not Radix's: `data-checked`/`data-unchecked`, not
 * `data-state=checked`. A ported Radix selector compiles fine and silently
 * never matches.
 */
const RadioGroupItem = ({ className, ...props }: RadioGroupItemProps) => (
    <RadioPrimitive.Root
        data-slot='radio-group-item'
        className={cn(
            'peer bg-background dark:bg-input/30 relative flex size-4 shrink-0 items-center justify-center rounded-full shadow-[inset_0_0_0_1px_rgba(0,6,46,0.28)] outline-none dark:not-focus-visible:shadow-[inset_0_0_0_1px_rgba(255,255,255,0.4)]',
            'transition-[background-color,box-shadow] duration-150 ease-out motion-reduce:transition-none',
            // Only while empty: a filled one would go gray and look disabled.
            'hover:data-unchecked:not-data-disabled:bg-hover dark:hover:data-unchecked:not-data-disabled:bg-input/50',
            'after:absolute after:-inset-x-3 after:-inset-y-2 pointer-coarse:after:-inset-3.5',
            'focus-visible:shadow-focus',
            'data-checked:bg-primary data-checked:text-primary-foreground dark:data-checked:bg-primary hover:data-checked:bg-primary/88 dark:hover:data-checked:bg-primary/88 data-checked:not-focus-visible:shadow-none',
            'aria-invalid:shadow-[inset_0_0_0_1px_var(--danger),0_0_0_3px_color-mix(in_srgb,var(--danger)_12%,transparent)]',
            // `data-disabled`, not `disabled:` -- see Checkbox.tsx.
            'data-disabled:cursor-not-allowed data-disabled:opacity-50',
            className
        )}
        {...props}
    >
        <RadioPrimitive.Indicator
            data-slot='radio-group-indicator'
            className='flex items-center justify-center text-current'
        >
            <span className='size-1.5 rounded-full bg-current' />
        </RadioPrimitive.Indicator>
    </RadioPrimitive.Root>
)

export default RadioGroupItem

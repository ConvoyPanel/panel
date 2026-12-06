import { cn } from '@/utils'
import { Switch as SwitchPrimitive } from '@base-ui/react/switch'

export interface SwitchProps extends SwitchPrimitive.Root.Props {}

/**
 * 32 by 20, a 16px thumb 2px in from either end (Components board): ink when
 * on, a light grey when off.
 *
 * In dark mode ink is near-white, so the thumb flips to the page colour when
 * on and stays light when off; a white thumb on a near-white track would
 * vanish.
 *
 * `dark:data-checked:` is load-bearing, not belt-and-braces: a `dark:` fill
 * and a `data-checked:` fill have equal specificity and Tailwind emits `dark:`
 * last, so without it every switch in dark mode rendered as off. Base UI marks
 * the off state `data-disabled`, never `:disabled` (see Checkbox.tsx).
 */
const Switch = ({ className, ...props }: SwitchProps) => (
    <SwitchPrimitive.Root
        data-slot='switch'
        className={cn(
            'peer bg-edge/75 relative inline-flex h-5 w-8 shrink-0 cursor-pointer items-center rounded-full p-0.5 outline-none',
            'transition-[background-color,box-shadow] duration-200 ease-out motion-reduce:transition-none',
            'focus-visible:shadow-focus data-checked:bg-primary dark:data-checked:bg-primary',
            'data-disabled:cursor-not-allowed data-disabled:opacity-50',
            className
        )}
        {...props}
    >
        <SwitchPrimitive.Thumb
            data-slot='switch-thumb'
            className={cn(
                'pointer-events-none block size-4 rounded-full bg-white shadow-[0_1px_2px_rgba(0,0,0,0.3)]',
                'transition-transform duration-200 ease-[cubic-bezier(0.23,1,0.32,1)] data-checked:translate-x-3 motion-reduce:transition-none',
                'dark:bg-foreground dark:data-checked:bg-primary-foreground'
            )}
        />
    </SwitchPrimitive.Root>
)

export default Switch

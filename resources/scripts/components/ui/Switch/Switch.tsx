import { cn } from '@/utils'
import { Switch as SwitchPrimitive } from '@base-ui/react/switch'

export interface SwitchProps extends SwitchPrimitive.Root.Props {}

/**
 * 32 by 20, a 16px thumb 2px in from either end (Components board). The
 * colors are the `--control-*` tokens: ink when on and a light gray when off
 * in light mode; in dark mode blue when on with a white thumb, and a gray
 * track with a dimmed thumb when off, so the two states never look like
 * mirror images of each other.
 *
 * Base UI marks the off state `data-disabled`, never `:disabled` (see
 * Checkbox.tsx).
 */
const Switch = ({ className, ...props }: SwitchProps) => (
    <SwitchPrimitive.Root
        data-slot='switch'
        className={cn(
            'peer bg-control-off relative inline-flex h-5 w-8 shrink-0 cursor-pointer items-center rounded-full p-0.5 outline-none',
            'transition-[background-color,box-shadow] duration-200 ease-out motion-reduce:transition-none',
            'focus-visible:shadow-focus data-checked:bg-control-on focus-visible:hover:shadow-focus not-data-disabled:hover:shadow-[0_0_0_3px_var(--hover)]',
            'data-disabled:cursor-not-allowed data-disabled:opacity-50',
            className
        )}
        {...props}
    >
        <SwitchPrimitive.Thumb
            data-slot='switch-thumb'
            className={cn(
                'bg-control-thumb-off data-checked:bg-control-thumb-on pointer-events-none block size-4 rounded-full shadow-[0_1px_2px_rgba(0,0,0,0.3)]',
                'transition-transform duration-200 ease-[cubic-bezier(0.23,1,0.32,1)] data-checked:translate-x-3 motion-reduce:transition-none'
            )}
        />
    </SwitchPrimitive.Root>
)

export default Switch

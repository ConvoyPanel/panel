import { cn } from '@/utils'
import { OTPInputContext } from 'input-otp'
import {
    ComponentPropsWithoutRef,
    ElementRef,
    forwardRef,
    useContext,
} from 'react'

const InputOTPSlot = forwardRef<
    ElementRef<'div'>,
    ComponentPropsWithoutRef<'div'> & { index: number }
>(({ index, className, ...props }, ref) => {
    const inputOTPContext = useContext(OTPInputContext)
    const { char, hasFakeCaret, isActive } = inputOTPContext.slots[index]

    return (
        <div
            ref={ref}
            data-slot={'input-otp-slot'}
            data-active={isActive || undefined}
            className={cn(
                // 36px cells joined into one field: the edge is a border here
                // (adjacent rings would double up at every seam); the active
                // cell lifts above its neighbours with the focus ring.
                'border-edge bg-background text-foreground first:rounded-l-control last:rounded-r-control aria-invalid:border-danger data-[active=true]:shadow-focus dark:bg-input/30 relative flex size-9 items-center justify-center border-y border-r text-sm tabular-nums transition-[box-shadow] duration-150 ease-out outline-none first:border-l data-[active=true]:z-10 data-[active=true]:aria-invalid:shadow-[0_0_0_1px_var(--danger),0_0_0_4px_color-mix(in_srgb,var(--danger)_12%,transparent)] motion-reduce:transition-none',
                className
            )}
            {...props}
        >
            {char}
            {hasFakeCaret && (
                <div className='pointer-events-none absolute inset-0 flex items-center justify-center'>
                    <div className='animate-caret-blink bg-foreground h-4 w-px duration-1000' />
                </div>
            )}
        </div>
    )
})
InputOTPSlot.displayName = 'InputOTPSlot'

export default InputOTPSlot

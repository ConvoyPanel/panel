import { cn } from '@/utils'
import { ComponentPropsWithoutRef, ElementRef, forwardRef } from 'react'

const InputOTPGroup = forwardRef<
    ElementRef<'div'>,
    ComponentPropsWithoutRef<'div'>
>(({ className, ...props }, ref) => (
    <div
        ref={ref}
        data-slot={'input-otp-group'}
        className={cn(
            'rounded-control flex items-center shadow-[0_1px_2px_rgba(0,0,0,0.06)]',
            className
        )}
        {...props}
    />
))
InputOTPGroup.displayName = 'InputOTPGroup'

export default InputOTPGroup

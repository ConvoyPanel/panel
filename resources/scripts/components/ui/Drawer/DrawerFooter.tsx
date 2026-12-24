import { cn } from '@/utils'
import { HTMLAttributes, ReactNode } from 'react'

interface Props extends HTMLAttributes<HTMLDivElement> {
    /** DialogFooter's left-hand secondary action; at the bottom of the stack here. */
    secondary?: ReactNode
}

/**
 * DialogFooter on a phone: the same actions as full-width buttons, the primary
 * on top where the thumb is, Cancel under it, and the secondary action last.
 * No bar or rule of its own, like the dialog's. They are 44px tall. On a phone
 * on its side they are the dialog's one line, as tall as there: stacked, they
 * left the form a few pixels.
 */
const DrawerFooter = ({ className, secondary, children, ...props }: Props) => (
    <div
        data-slot={'drawer-footer'}
        className={cn(
            'short:flex-row short:flex-wrap short:justify-end short:mt-0 short:pt-2 short:pb-[max(0.5rem,var(--safe-bottom))] mt-auto flex shrink-0 flex-col-reverse gap-2 p-4 pb-[max(1rem,var(--safe-bottom))]',
            'short:**:data-[slot=button]:h-9 **:data-[slot=button]:h-11',
            className
        )}
        {...props}
    >
        {secondary && (
            <div
                data-slot={'drawer-footer-secondary'}
                className={'short:mr-auto flex flex-col'}
            >
                {secondary}
            </div>
        )}
        {children}
    </div>
)
DrawerFooter.displayName = 'DrawerFooter'

export default DrawerFooter

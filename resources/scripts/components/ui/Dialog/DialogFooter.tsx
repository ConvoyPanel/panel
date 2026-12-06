import { cn } from '@/utils'
import { HTMLAttributes, ReactNode } from 'react'

export interface DialogFooterProps extends HTMLAttributes<HTMLDivElement> {
    /**
     * A second, quieter way forward that sits on the left, apart from the
     * Cancel and primary pair on the right: "More options" on the New server
     * dialog. Pass a `ghost` Button.
     */
    secondary?: ReactNode
}

/**
 * The actions row at the foot of a dialog (the NewServerQuick board): Cancel
 * then the primary on the right, 8px apart, and an optional secondary action
 * on the left. No bar or rule of its own; the popup's 16px gap and 4px here
 * set it off from the body.
 */
const DialogFooter = ({
    className,
    secondary,
    children,
    ...props
}: DialogFooterProps) => (
    <div
        data-slot={'dialog-footer'}
        className={cn(
            'flex flex-wrap items-center justify-end gap-2 pt-1',
            className
        )}
        {...props}
    >
        {secondary && (
            <div
                data-slot={'dialog-footer-secondary'}
                className={'mr-auto flex items-center gap-2'}
            >
                {secondary}
            </div>
        )}
        {children}
    </div>
)
DialogFooter.displayName = 'DialogFooter'

export default DialogFooter

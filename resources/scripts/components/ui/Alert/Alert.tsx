import { cn } from '@/utils'
import {
    IconAlertTriangle,
    IconCircleCheck,
    IconInfoCircle,
} from '@tabler/icons-react'
import type { VariantProps } from 'class-variance-authority'
import { HTMLAttributes, ReactNode, forwardRef } from 'react'

import alertVariants from './Alert.variants'

type Variant = NonNullable<VariantProps<typeof alertVariants>['variant']>

const marks: Record<Variant, typeof IconInfoCircle> = {
    default: IconInfoCircle,
    info: IconInfoCircle,
    warning: IconAlertTriangle,
    destructive: IconAlertTriangle,
    success: IconCircleCheck,
}

interface AlertProps
    extends HTMLAttributes<HTMLDivElement>, VariantProps<typeof alertVariants> {
    /**
     * The mark on the first line. Each variant has its own; pass an icon to
     * replace it or `false` for none. An icon given as the first child (the
     * older way) also replaces it.
     */
    icon?: ReactNode | false
}

/**
 * Compose with `AlertTitle` (optional), `AlertDescription` and `AlertAction`
 * (optional, a small button or link on the right).
 */
const Alert = forwardRef<HTMLDivElement, AlertProps>(
    ({ className, variant, icon, children, ...props }, ref) => {
        const Mark = marks[variant ?? 'default']

        return (
            <div
                ref={ref}
                role='alert'
                data-slot={'alert'}
                className={cn(
                    alertVariants({ variant }),
                    '[&:has(>svg)>[data-slot=alert-mark]]:hidden',
                    className
                )}
                {...props}
            >
                {icon !== false && (
                    <span
                        aria-hidden
                        data-slot={'alert-mark'}
                        className={
                            'col-start-1 row-span-2 row-start-1 mt-0.5 flex size-4 shrink-0 items-center justify-center [&>svg]:size-4'
                        }
                    >
                        {icon ?? <Mark stroke={2} />}
                    </span>
                )}
                {children}
            </div>
        )
    }
)
Alert.displayName = 'Alert'

export default Alert

import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

type CardTitleProps = HTMLAttributes<HTMLHeadingElement> & {
    as?: 'h1' | 'h2' | 'h3' | 'h4' | 'h5' | 'h6'
}

/** 14/20, 500, ink: the tray's title. Renders an `<h2>`; override with `as`. */
const CardTitle = forwardRef<HTMLHeadingElement, CardTitleProps>(
    ({ as: Component = 'h2', className, ...props }, ref) => (
        <Component
            ref={ref}
            data-slot='card-title'
            className={cn(
                'text-foreground col-start-1 min-w-0 text-sm leading-5 font-medium',
                className
            )}
            {...props}
        />
    )
)
CardTitle.displayName = 'CardTitle'

export default CardTitle

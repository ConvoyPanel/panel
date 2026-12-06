import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

/**
 * 13/20 muted, under the title. Optional, and usually better left out: a
 * title that needs a sentence to explain it is the wrong title (AGENTS.md,
 * "Don't write page subtitles"). For a count or a state beside the title,
 * use `CardAction` instead.
 */
const CardDescription = forwardRef<
    HTMLParagraphElement,
    HTMLAttributes<HTMLParagraphElement>
>(({ className, ...props }, ref) => (
    <p
        ref={ref}
        data-slot='card-description'
        className={cn(
            'text-hint',
            'text-muted-foreground col-start-1 min-w-0',
            className
        )}
        {...props}
    />
))
CardDescription.displayName = 'CardDescription'

export default CardDescription

import { cn } from '@/utils'
import { ComponentProps } from 'react'

/**
 * The content column inside the panel: 24px 32px 32px padding (16px below
 * `sm`) with 20px between sections. Its width cap and the `@container` the
 * pages' container queries measure live on AppLayout's `<main>` around it.
 */
const ContentContainer = ({ className, ...props }: ComponentProps<'div'>) => {
    return (
        <div
            className={cn(
                'flex min-w-0 flex-col gap-5 px-4 pt-4 pb-6 sm:px-8 sm:pt-6 sm:pb-8',
                className
            )}
            {...props}
        />
    )
}

export default ContentContainer

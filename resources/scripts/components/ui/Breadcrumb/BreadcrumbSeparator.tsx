import { cn } from '@/utils'
import { IconChevronRight } from '@tabler/icons-react'
import { ComponentProps } from 'react'

const BreadcrumbSeparator = ({
    children,
    className,
    ...props
}: ComponentProps<'li'>) => (
    <li
        role='presentation'
        aria-hidden='true'
        className={cn('text-placeholder [&>svg]:size-3.5', className)}
        {...props}
    >
        {children ?? <IconChevronRight stroke={2} />}
    </li>
)
BreadcrumbSeparator.displayName = 'BreadcrumbSeparator'

export default BreadcrumbSeparator

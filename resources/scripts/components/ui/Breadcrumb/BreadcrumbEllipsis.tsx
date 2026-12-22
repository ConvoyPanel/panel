import { cn } from '@/utils'
import { Trans } from '@lingui/react/macro'
import { IconDots } from '@tabler/icons-react'
import { ComponentProps } from 'react'

const BreadcrumbEllipsis = ({
    className,
    ...props
}: ComponentProps<'span'>) => (
    <span
        role='presentation'
        aria-hidden='true'
        className={cn('flex size-7 items-center justify-center', className)}
        {...props}
    >
        <IconDots className='size-4' />
        <span className='sr-only'>
            <Trans>More</Trans>
        </span>
    </span>
)
BreadcrumbEllipsis.displayName = 'BreadcrumbEllipsis'

export default BreadcrumbEllipsis

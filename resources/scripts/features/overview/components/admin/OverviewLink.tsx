import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import type { AdminPermission } from '@/features/roles/types.ts'
import { cn } from '@/utils'
import { Link, type LinkProps } from '@tanstack/react-router'
import { ReactNode } from 'react'

/**
 * The label of a figure that opens the list behind it. The link covers the
 * whole tile or row it is in, which has to be `relative`. A role that can't
 * open the list, or an empty one, gets the text alone.
 */
const OverviewLink = ({
    link,
    permission,
    disabled = false,
    className,
    children,
}: {
    link: LinkProps
    permission: AdminPermission
    disabled?: boolean
    className?: string
    children: ReactNode
}) => {
    const canOpen = useAdminPermission(permission)

    if (!canOpen || disabled) {
        return <span className={className}>{children}</span>
    }

    return (
        <Link
            {...link}
            className={cn(
                'hover:after:bg-foreground/[0.025] static outline-none after:absolute after:inset-0 after:transition-colors',
                'focus-visible:after:ring-ring focus-visible:after:ring-2 focus-visible:after:ring-inset',
                className
            )}
        >
            {children}
        </Link>
    )
}

export default OverviewLink

import { usePageAccess } from '@/features/auth/page-access.ts'
import {
    type AnyRouter,
    Link,
    type LinkComponentProps,
    useRouter,
} from '@tanstack/react-router'
import type { ReactNode } from 'react'

type Props = Omit<LinkComponentProps, 'children'> & {
    children?: ReactNode
}

/** A link to an admin page, or its text for a role that can't open the page. */
const PageLink = ({ children, className, ...link }: Props) => {
    const router: AnyRouter = useRouter()
    const canOpen = usePageAccess()

    if (!canOpen(router.buildLocation(link as never).pathname)) {
        return <span className={className}>{children}</span>
    }

    return (
        <Link {...link} className={className}>
            {children}
        </Link>
    )
}

export default PageLink

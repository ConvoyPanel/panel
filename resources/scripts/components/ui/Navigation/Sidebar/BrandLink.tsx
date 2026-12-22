import { cn } from '@/utils'
import { Link, useLocation } from '@tanstack/react-router'

import LogoWithName from '@/components/ui/Branding/LogoWithName.tsx'

interface Props {
    collapsed?: boolean
}

/**
 * The mark and wordmark at the top of the sidebar, linking to the workspace's
 * home. Collapsed, the padding goes from 8 to 7 so the 18px mark sits centered
 * in the 32px column of the 52px rail.
 */
const BrandLink = ({ collapsed }: Props) => {
    const pathname = useLocation({ select: l => l.pathname })
    const isAdmin = pathname.startsWith('/admin')

    return (
        <Link
            to={isAdmin ? '/admin' : '/'}
            aria-label={'Convoy'}
            className={cn(
                'ease-drawer focus-visible:shadow-focus flex shrink-0 rounded-[7px] transition-[padding] duration-240 outline-none motion-reduce:transition-none',
                collapsed ? 'px-[7px]' : 'px-2'
            )}
        >
            <LogoWithName nameHidden={collapsed} />
        </Link>
    )
}

export default BrandLink

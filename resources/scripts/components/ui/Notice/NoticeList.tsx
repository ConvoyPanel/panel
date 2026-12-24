import { cn } from '@/utils'
import type { ReactNode } from 'react'

interface Props {
    className?: string
    children: ReactNode
}

/** Notices under each other. It takes no space while none of them shows. */
const NoticeList = ({ className, children }: Props) => (
    <div
        data-slot={'notice-list'}
        className={cn('flex min-w-0 flex-col gap-1.5 empty:hidden', className)}
    >
        {children}
    </div>
)

export default NoticeList

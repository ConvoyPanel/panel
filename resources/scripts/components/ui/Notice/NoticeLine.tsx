import { cn } from '@/utils'
import type { ReactNode } from 'react'

import NoticeDot from './NoticeDot.tsx'

interface Props {
    /**
     * What to do about it: a `size='sm'` outline button, after the text. Leave
     * it out where the page has the button already, and mark that one with a
     * `NoticeDot`.
     */
    action?: ReactNode
    className?: string
    children: ReactNode
}

/**
 * Something about the page that needs a look: an amber dot and one or two
 * sentences in ink, without a box or a title.
 *
 * On a page with a `PageToolbar` it is a child of the toolbar, level with the
 * buttons. On others it goes under the heading, and in a dialog above the
 * fields. Several go in a `NoticeList`. Long text wraps early, so the action
 * stays beside it.
 */
const NoticeLine = ({ action, className, children }: Props) => (
    <div
        role={'status'}
        data-slot={'notice-line'}
        className={cn(
            'text-foreground flex min-w-0 items-center gap-3 text-sm leading-5',
            className
        )}
    >
        <span className={'flex min-w-0 items-start gap-[7px]'}>
            <NoticeDot className={'mt-[6.5px]'} />
            <span
                className={
                    'min-w-0 tabular-nums max-sm:text-balance sm:max-w-lg sm:text-pretty'
                }
            >
                {children}
            </span>
        </span>
        {action}
    </div>
)

export default NoticeLine

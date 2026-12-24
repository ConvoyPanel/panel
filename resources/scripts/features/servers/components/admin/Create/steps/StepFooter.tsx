import type { ReactNode } from 'react'

import { PageFooterBar } from '@/components/ui/FormToolbar'

interface Props {
    /** Left out on the first step. */
    back?: ReactNode
    /** A quiet action beside Back, such as Save as preset. */
    extra?: ReactNode
    /** Left out on a phone, where the browser's Back and the menu leave. */
    cancel: ReactNode
    /** Continue, or what the last step does. */
    children: ReactNode
}

/** The buttons of a stepped page (New server, Import server), at the bottom of the window. */
const StepFooter = ({ back, extra, cancel, children }: Props) => (
    <PageFooterBar>
        <div
            className={
                'flex flex-wrap items-center gap-1 empty:hidden sm:gap-2'
            }
        >
            {back}
            {extra}
        </div>
        {/* On a phone they wrap one by one, and the last fills its line. */}
        <div
            className={
                'ml-auto flex flex-wrap items-center justify-end gap-2 max-sm:contents max-sm:*:last:grow'
            }
        >
            <span className={'hidden sm:contents'}>{cancel}</span>
            {children}
        </div>
    </PageFooterBar>
)

export default StepFooter

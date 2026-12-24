import type { ReactNode } from 'react'

interface Props {
    /** Left out on the first step. */
    back?: ReactNode
    /** A quiet action beside Back, such as Save as preset. */
    extra?: ReactNode
    cancel: ReactNode
    /** Continue, or what the last step does. */
    children: ReactNode
}

/**
 * The buttons under a stepped page (New server, Import server). In one row
 * where the step's column is wide enough; in a narrow one, Back and the button
 * that moves on share the width and the rest goes on a line below, so nothing
 * runs off the screen in any language.
 */
const StepFooter = ({ back, extra, cancel, children }: Props) => (
    <div className={'flex flex-wrap items-center gap-2'}>
        {back && (
            <div className={'order-1 flex grow *:grow @lg:order-0 @lg:grow-0'}>
                {back}
            </div>
        )}
        <div
            className={
                'order-3 flex basis-full flex-wrap items-center justify-between gap-2 @lg:contents'
            }
        >
            {extra}
            <div className={'ml-auto'}>{cancel}</div>
        </div>
        <div
            className={
                'order-2 flex grow-2 basis-0 flex-wrap gap-2 *:grow @lg:order-0 @lg:grow-0 @lg:basis-auto @lg:flex-nowrap'
            }
        >
            {children}
        </div>
    </div>
)

export default StepFooter

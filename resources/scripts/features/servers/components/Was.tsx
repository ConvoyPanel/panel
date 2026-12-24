import { Trans } from '@lingui/react/macro'
import { Fragment } from 'react'

/** A long address, which may only break after a colon. */
export const Breakable = ({ children }: { children: string }) =>
    children.split(/(?<=:)/).map((part, index) => (
        <Fragment key={index}>
            {index > 0 && <wbr />}
            {part}
        </Fragment>
    ))

/** What a value was before it changed, small and under the new one. */
export const WasLine = ({ children }: { children: string }) => (
    <span
        className={
            'text-muted-foreground text-[13px] leading-[18px] font-normal text-balance'
        }
    >
        <Trans>
            was <Breakable>{children}</Breakable>
        </Trans>
    </span>
)

/** A new value, and under it what it was. */
const Was = ({ from, to }: { from: string; to: string }) => (
    <span className={'flex flex-col items-end'}>
        <span className={'text-balance'}>
            <Breakable>{to}</Breakable>
        </span>
        <WasLine>{from}</WasLine>
    </span>
)

export default Was

import { Fragment, ReactNode } from 'react'

/**
 * The line under a page heading that says what the subject is (AGENTS.md:
 * the identity line belongs to the heading). Facts are split by the same 3px
 * dot the node overview uses.
 */
const IdentityLine = ({ parts }: { parts: ReactNode[] }) => {
    const shown = parts.filter(Boolean)

    if (shown.length === 0) return null

    return (
        <div
            className={
                'text-muted-foreground flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 tabular-nums'
            }
        >
            {shown.map((part, index) => (
                <Fragment key={index}>
                    {index > 0 && (
                        <span
                            aria-hidden
                            className={'bg-placeholder size-[3px] rounded-full'}
                        />
                    )}
                    <span className={'min-w-0 break-words'}>{part}</span>
                </Fragment>
            ))}
        </div>
    )
}

export default IdentityLine

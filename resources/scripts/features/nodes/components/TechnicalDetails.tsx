import { Trans } from '@lingui/react/macro'
import { IconChevronRight } from '@tabler/icons-react'

/** The error as it came, closed until someone wants it. */
const TechnicalDetails = ({ children }: { children: string }) => (
    <details className={'group/details'}>
        <summary
            className={
                'text-muted-foreground hover:text-foreground flex cursor-pointer list-none items-center gap-1 text-sm [&::-webkit-details-marker]:hidden'
            }
        >
            <IconChevronRight
                className={
                    'size-3.5 transition-transform group-open/details:rotate-90'
                }
            />
            <Trans>Technical details</Trans>
        </summary>
        <p
            className={
                'text-muted-foreground mt-2 font-mono text-xs leading-relaxed break-words'
            }
        >
            {children}
        </p>
    </details>
)

export default TechnicalDetails

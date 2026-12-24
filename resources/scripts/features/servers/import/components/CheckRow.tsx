import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { IconCheck } from '@tabler/icons-react'
import { ReactNode } from 'react'

/** A row that needs nothing more: a green check. */
const SettledMark = () => {
    const { t } = useLingui()

    return (
        <span
            role={'img'}
            aria-label={t`Settled`}
            className={'text-success-text'}
        >
            <IconCheck className={'size-4'} stroke={2.4} />
        </span>
    )
}

/** A row that still needs a choice: a filled gray circle. */
const OpenMark = () => {
    const { t } = useLingui()

    return (
        <span
            role={'img'}
            aria-label={t`Needs a choice`}
            className={'bg-segment block size-3.5 rounded-full'}
        />
    )
}

interface Props {
    settled: boolean
    /** A key before the value, for the net0 rows (Bridge, VLAN tag). */
    label?: ReactNode
    children: ReactNode
    /** Why the row needs a choice, or what was chosen. */
    detail?: ReactNode
    actions?: ReactNode
}

/**
 * One row of the Network step's checklist (ImportNetworkMarks board, B):
 * every row starts with a check once it is settled, or a gray circle while
 * it needs a choice.
 */
const CheckRow = ({ settled, label, children, detail, actions }: Props) => (
    <div
        className={
            'flex min-h-13 flex-wrap items-center justify-between gap-x-4 gap-y-2 py-2 pr-3 pl-4'
        }
    >
        {/* The buttons go under a value they'd leave too little room for. */}
        <span className={'flex min-w-0 grow basis-60 flex-col gap-0.5'}>
            <span className={'flex min-w-0 items-center gap-2.5'}>
                <span className={'grid w-4 shrink-0 place-items-center'}>
                    {settled ? <SettledMark /> : <OpenMark />}
                </span>
                {label && (
                    <span
                        className={'text-muted-foreground w-[110px] shrink-0'}
                    >
                        {label}
                    </span>
                )}
                <span
                    className={
                        'text-foreground truncate font-medium tabular-nums'
                    }
                >
                    {children}
                </span>
            </span>
            {detail && (
                <span
                    className={cn(
                        'text-hint text-muted-foreground pl-6.5',
                        label && '@md:pl-[146px]'
                    )}
                >
                    {detail}
                </span>
            )}
        </span>
        {actions && (
            <span className={'ml-6.5 flex flex-wrap gap-2 @md:ml-0'}>
                {actions}
            </span>
        )}
    </div>
)

export default CheckRow

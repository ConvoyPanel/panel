import { cn } from '@/utils'

interface Props {
    codes: string[]
    className?: string
}

/**
 * The codes themselves, as a two-column block on the tray grey.
 *
 * Shared by the reveal step of each enable flow and the recovery-codes dialog so
 * a code looks the same wherever it is read from. These get transcribed by hand
 * onto paper, so the tabular figures and the panel are doing real work, not
 * decoration.
 */
const RecoveryCodeList = ({ codes, className }: Props) => (
    <ul
        className={cn(
            'bg-tray rounded-card shadow-tray text-foreground grid grid-cols-2 gap-x-4 gap-y-1.5 p-4 text-center text-sm tabular-nums',
            className
        )}
    >
        {codes.map(code => (
            <li key={code} className={'select-all'}>
                {code}
            </li>
        ))}
    </ul>
)

export default RecoveryCodeList

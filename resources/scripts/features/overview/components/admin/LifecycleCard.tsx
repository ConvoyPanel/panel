import { cn } from '@/utils'

import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'

import { num } from './overview-helpers'

type Breakdown = App.Data.Admin.Overview.ServerBreakdownData

/*
 * The lifecycle buckets partition the fleet and add up to the total.
 * Suspension is a separate axis that overlaps all of them, so its row says
 * so instead of competing for the same servers.
 */
const LIFECYCLE: ReadonlyArray<
    [keyof Omit<Breakdown, 'total' | 'lifecycles' | 'flagged'>, string, string]
> = [
    ['ready', 'Ready', 'bg-success'],
    ['installing', 'Installing', 'bg-focus'],
    ['restoring', 'Restoring', 'bg-focus'],
    ['deleting', 'Deleting', 'bg-placeholder'],
    ['failed', 'Failed', 'bg-danger'],
    ['suspended', 'Suspended', 'bg-warning'],
]

/** Dot rows with their counts, 40px each (Dashboard board). */
const LifecycleCard = ({ servers }: { servers: Breakdown }) => (
    <Card>
        <CardHeader>
            <CardTitle>Servers by lifecycle</CardTitle>
            <CardAction>{num(servers.total)} total</CardAction>
        </CardHeader>
        <CardContent variant={'rows'}>
            {LIFECYCLE.map(([key, label, dot]) => (
                <CardRow key={key} className={'min-h-10'}>
                    <span className={'flex min-w-0 items-center gap-2'}>
                        <span
                            aria-hidden
                            className={cn(
                                'size-[7px] shrink-0 rounded-full',
                                dot
                            )}
                        />
                        <span className={'text-foreground'}>{label}</span>
                        {key === 'suspended' && (
                            <span className={'text-hint text-faint truncate'}>
                                also counted above
                            </span>
                        )}
                    </span>
                    <span
                        className={'text-foreground font-medium tabular-nums'}
                    >
                        {num(servers[key])}
                    </span>
                </CardRow>
            ))}
        </CardContent>
    </Card>
)

export default LifecycleCard

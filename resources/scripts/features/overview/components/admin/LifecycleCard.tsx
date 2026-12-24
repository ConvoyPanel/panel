import { cn } from '@/utils'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import type { LinkProps } from '@tanstack/react-router'

import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'

import OverviewLink from './OverviewLink'
import { num } from './overview-helpers'

type Breakdown = App.Data.Admin.Overview.ServerBreakdownData

/*
 * Ready leaves out suspended servers, which the Suspended row counts instead.
 * Each key is also the server list's `status` filter.
 */
const LIFECYCLE: ReadonlyArray<
    [
        keyof Pick<
            Breakdown,
            | 'ready'
            | 'waiting'
            | 'installing'
            | 'restoring'
            | 'migrating'
            | 'deleting'
            | 'failed'
            | 'suspended'
        >,
        MessageDescriptor,
        string,
    ]
> = [
    ['ready', msg`Ready`, 'bg-success'],
    ['waiting', msg`Waiting for the owner`, 'bg-placeholder'],
    ['installing', msg`Installing`, 'bg-focus'],
    ['restoring', msg`Restoring`, 'bg-focus'],
    ['migrating', msg`Migrating`, 'bg-focus'],
    ['deleting', msg`Deleting`, 'bg-placeholder'],
    ['failed', msg`Failed`, 'bg-danger'],
    ['suspended', msg`Suspended`, 'bg-warning'],
]

/** Dot rows with their counts, 40px each (Dashboard board). */
const LifecycleCard = ({ servers }: { servers: Breakdown }) => {
    const { i18n } = useLingui()
    const total = num(servers.total)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Servers by lifecycle</Trans>
                </CardTitle>
                <CardAction>
                    <Trans>{total} total</Trans>
                </CardAction>
            </CardHeader>
            <CardContent variant={'rows'}>
                {LIFECYCLE.map(([key, label, dot]) => (
                    <CardRow key={key} className={'relative min-h-10'}>
                        <span className={'flex min-w-0 items-center gap-2'}>
                            <span
                                aria-hidden
                                className={cn(
                                    'size-[7px] shrink-0 rounded-full',
                                    dot
                                )}
                            />
                            <OverviewLink
                                link={
                                    {
                                        to: '/admin/servers',
                                        search: { status: key },
                                    } as LinkProps
                                }
                                permission={'servers.read'}
                                disabled={servers[key] === 0}
                                className={'text-foreground'}
                            >
                                {i18n._(label)}
                            </OverviewLink>
                        </span>
                        <span
                            className={
                                'text-foreground font-medium tabular-nums'
                            }
                        >
                            {num(servers[key])}
                        </span>
                    </CardRow>
                ))}
            </CardContent>
        </Card>
    )
}

export default LifecycleCard

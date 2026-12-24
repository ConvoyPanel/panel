import type {
    MigrationPlan,
    MigrationPreview,
} from '@/features/servers/admin/migration.ts'
import Was from '@/features/servers/components/Was.tsx'
import { formatBytes } from '@/features/servers/storage/api.ts'
import { formatNumber } from '@/utils/format.ts'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import type { ReactNode } from 'react'

import {
    Card,
    CardContent,
    CardDetail,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'

/** Forwards named one by one before the rest are only counted. */
const MAX_PORTS = 5

interface Props {
    plan: MigrationPlan
    preview: MigrationPreview
    /** The server's disk, for how long it's off. */
    disk: number
}

/** What a move does to the server, before it starts. */
const WhatChanges = ({ plan, preview, disk }: Props) => {
    const { t, i18n } = useLingui()
    const { candidate, changes } = preview

    if (!changes) return null

    const { storages, addresses, ports, portForwardCount } = changes
    const list = new Intl.ListFormat(i18n.locale)
    const storage = preview.storages.find(({ id }) => id === preview.storageId)
    const hiddenPorts = ports.length - MAX_PORTS

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>What changes</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent variant={'rows'} as={'dl'}>
                <CardDetail label={t`Downtime`}>
                    <Downtime
                        isRunning={plan.isRunning}
                        isOnline={candidate.canMigrateOnline}
                        // A move that leaves the disks on shared storage only
                        // restarts it.
                        copied={
                            candidate.transport === 'anchor' ||
                            preview.storages.length > 0
                                ? formatBytes(disk, 0)
                                : null
                        }
                    />
                </CardDetail>
                {storages.length > 0 ? (
                    <CardDetail label={t`Storage`}>
                        <Was
                            from={list.format(storages.map(({ from }) => from))}
                            to={storages[0].to}
                        />
                    </CardDetail>
                ) : (
                    (storage || preview.storages.length === 0) && (
                        <CardDetail label={t`Storage`}>
                            <Same>
                                {storage ? (
                                    <Trans>Stays on {storage.name}</Trans>
                                ) : (
                                    <Trans>Stays the same</Trans>
                                )}
                            </Same>
                        </CardDetail>
                    )
                )}
                {addresses.length > 0 ? (
                    addresses.map(({ version, from, to }) => (
                        <CardDetail
                            key={from}
                            // Short enough that a long IPv6 address fits beside
                            // it on a phone.
                            label={version === 'ipv4' ? 'IPv4' : 'IPv6'}
                        >
                            <Was from={from} to={to} />
                        </CardDetail>
                    ))
                ) : (
                    <CardDetail label={t`Addresses`}>
                        <Same>
                            {preview.preserved.length > 0 ? (
                                <Trans>Stay the same</Trans>
                            ) : (
                                <Trans>None</Trans>
                            )}
                        </Same>
                    </CardDetail>
                )}
                {ports.length === 0 && (
                    <CardDetail label={t`Port forwards`}>
                        <Same>
                            {portForwardCount > 0 ? (
                                <Trans>Stay the same</Trans>
                            ) : (
                                <Trans>None</Trans>
                            )}
                        </Same>
                    </CardDetail>
                )}
                {ports.slice(0, MAX_PORTS).map(port => {
                    const privatePort = port.privatePort

                    return (
                        <CardDetail
                            key={`${port.protocol}:${port.from}`}
                            label={t`Forward to port ${privatePort}`}
                        >
                            <Was
                                from={port.from}
                                to={port.to ?? t`Stops working`}
                            />
                        </CardDetail>
                    )
                })}
                {hiddenPorts > 0 && (
                    <CardDetail label={t`Other forwards`}>
                        <Plural
                            value={hiddenPorts}
                            one={'# more changes'}
                            other={'# more change'}
                        />
                    </CardDetail>
                )}
                <CardDetail label={t`Backups`} valueClassName={'text-balance'}>
                    <Backups
                        count={changes.backupCount}
                        stranded={changes.strandedBackupCount}
                        node={plan.sourceNodeName}
                    />
                </CardDetail>
            </CardContent>
        </Card>
    )
}

/** A value that stays as it is, which nobody has to read. */
const Same = ({ children }: { children: ReactNode }) => (
    <span className={'text-muted-foreground font-normal'}>{children}</span>
)

const Downtime = ({
    isRunning,
    isOnline,
    copied,
}: {
    isRunning: boolean
    isOnline: boolean
    copied: string | null
}) => {
    if (!isRunning || isOnline) {
        return (
            <Same>
                {isRunning ? (
                    <Trans>None</Trans>
                ) : (
                    <Trans>None, the server is off</Trans>
                )}
            </Same>
        )
    }

    return copied ? (
        <Trans>Off while {copied} is copied</Trans>
    ) : (
        <Trans>Stops and starts again</Trans>
    )
}

const Backups = ({
    count,
    stranded,
    node,
}: {
    count: number
    stranded: number
    node: string
}) => {
    if (stranded === 0) {
        return (
            <Same>
                {count > 0 ? (
                    <Trans>Can still be restored</Trans>
                ) : (
                    <Trans>None</Trans>
                )}
            </Same>
        )
    }

    const total = formatNumber(count)

    return stranded === count ? (
        <Plural
            value={stranded}
            one={`# stays on ${node} and can’t be restored`}
            other={`# stay on ${node} and can’t be restored`}
        />
    ) : (
        <Plural
            value={stranded}
            one={`# of ${total} stays on ${node} and can’t be restored`}
            other={`# of ${total} stay on ${node} and can’t be restored`}
        />
    )
}

export default WhatChanges

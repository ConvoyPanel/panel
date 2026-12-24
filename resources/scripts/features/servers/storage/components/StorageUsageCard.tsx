import { NEARLY_FULL } from '@/features/servers/components/client/Overview/usage.ts'
import { useServer, useServerResources } from '@/features/servers/detail/api.ts'
import { formatBytes } from '@/features/servers/storage/api.ts'
import { NODE_UNREACHABLE, getApiErrorCode } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { LinearProgressBar } from '@/components/ui/Progress'
import Skeleton from '@/components/ui/Skeleton.tsx'

interface Props {
    uuid: string
}

/**
 * How full the server is, and against what.
 *
 * There are two sizes here and they are not the same number: the guest agent
 * reports the filesystem it can see, while the server record holds the block
 * device Convoy provisioned. The gap between them — unpartitioned space, a
 * filesystem that has not been grown into its disk — is most of the reason
 * someone opens this page, so both are stated rather than one silently standing
 * in for the other.
 */
const StorageUsageCard = ({ uuid }: Props) => {
    const { t } = useLingui()
    const { data: server } = useServer(uuid)
    const { data: usage, isLoading, isError, error } = useServerResources(uuid)

    const provisioned = server?.disk ?? 0
    const hasUsage = usage !== undefined && usage.totalBytes > 0
    const percent = hasUsage
        ? Math.min(100, Math.round((usage.usedBytes / usage.totalBytes) * 100))
        : 0

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Filesystem usage</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent className={'flex-1'}>
                {isLoading ? (
                    <Skeleton className={'h-28 w-full'} />
                ) : isError || !hasUsage ? (
                    <div className={'flex flex-col gap-3 text-sm'}>
                        {getApiErrorCode(error) === NODE_UNREACHABLE ? (
                            <p className={'text-muted-foreground'}>
                                <Trans>
                                    Can't be read until the server's node is
                                    back.
                                </Trans>
                            </p>
                        ) : (
                            <p className={'text-muted-foreground'}>
                                <Trans>
                                    The guest agent isn’t answering, so there’s
                                    nothing to report on how full the filesystem
                                    is. Install and start{' '}
                                    <code className={'font-mono'}>
                                        qemu-guest-agent
                                    </code>{' '}
                                    inside the server to see usage here.
                                </Trans>
                            </p>
                        )}
                        {provisioned > 0 && (
                            <Row
                                label={t`Provisioned`}
                                value={formatBytes(provisioned)}
                            />
                        )}
                    </div>
                ) : (
                    <div className={'flex flex-col gap-4'}>
                        <div className={'flex flex-col gap-2'}>
                            <p className={'flex items-baseline gap-2'}>
                                <span
                                    className={
                                        'text-figure text-foreground tabular-nums'
                                    }
                                >
                                    {formatBytes(usage.usedBytes)}
                                </span>
                                <span
                                    className={
                                        'text-muted-foreground text-sm tabular-nums'
                                    }
                                >
                                    <Trans>used · {percent}%</Trans>
                                </span>
                            </p>
                            <LinearProgressBar
                                value={percent}
                                indicatorClassName={
                                    percent >= NEARLY_FULL * 100
                                        ? 'bg-danger'
                                        : 'bg-chart-disk'
                                }
                                aria-label={t`${percent}% of the filesystem is used`}
                            />
                        </div>

                        <div className={'flex flex-col'}>
                            <Row
                                label={t`Filesystem`}
                                value={formatBytes(usage.totalBytes)}
                            />
                            <Row
                                label={t`Free`}
                                value={formatBytes(
                                    Math.max(
                                        0,
                                        usage.totalBytes - usage.usedBytes
                                    )
                                )}
                            />
                            {provisioned > 0 && (
                                <Row
                                    label={t`Provisioned`}
                                    value={formatBytes(provisioned)}
                                />
                            )}
                        </div>
                    </div>
                )}
            </CardContent>
        </Card>
    )
}

const Row = ({ label, value }: { label: string; value: string }) => (
    <div
        className={
            'flex items-baseline justify-between border-t py-2 text-sm first:border-t-0'
        }
    >
        <span className={'text-muted-foreground'}>{label}</span>
        <span className={'tabular-nums'}>{value}</span>
    </div>
)

export default StorageUsageCard

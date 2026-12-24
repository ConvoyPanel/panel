import { useServer, useServerResources } from '@/features/servers/detail/api.ts'
import { formatBytes } from '@/features/servers/storage/api.ts'
import { NODE_UNREACHABLE, getApiErrorCode } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { UsageMeter } from '@/components/ui/Progress'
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
        ? Math.min(100, Math.floor((usage.usedBytes / usage.totalBytes) * 100))
        : 0
    const total = formatBytes(usage?.totalBytes ?? 0)
    const free = formatBytes(
        Math.max(0, (usage?.totalBytes ?? 0) - (usage?.usedBytes ?? 0))
    )
    const diskSize = formatBytes(provisioned)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Filesystem usage</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent className={'flex-1'}>
                {isLoading ? (
                    <Skeleton className={'h-16 w-full'} />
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
                        {provisioned > 0 && <p>{t`Disk size ${diskSize}`}</p>}
                    </div>
                ) : (
                    <UsageMeter
                        value={formatBytes(usage.usedBytes)}
                        of={t`of ${total} used`}
                        aside={t`${free} free`}
                        percent={percent}
                        label={t`${percent}% of the filesystem is used`}
                        notes={
                            provisioned > 0 ? [t`Disk size ${diskSize}`] : []
                        }
                    />
                )}
            </CardContent>
        </Card>
    )
}

export default StorageUsageCard

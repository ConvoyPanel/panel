import { nodeQueries } from '@/features/nodes/api.ts'
import {
    checkForUpdates,
    updateQueries,
    useUpdateStatus,
} from '@/features/updates/api.ts'
import updateSummary, {
    lastChecked,
    releaseLine,
} from '@/features/updates/status.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconExternalLink } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'

import { queryClient } from '@/lib/query-client.ts'

import { Badge } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardDetail,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

/**
 * The installed version and where the comparison came from, as detail rows.
 * An available update is a condition, so it is a pill beside the version; an
 * up-to-date panel says so quietly.
 */
const UpdateStatusCard = () => {
    const { t } = useLingui()
    const { data: status, isLoading } = useUpdateStatus()
    const mutateStatus = useQueryMutator(updateQueries.status().queryKey)

    const { mutate: check, isPending } = useMutation({
        mutationFn: checkForUpdates,
        onSuccess: async checked => {
            await mutateStatus(() => checked)
            // It looked up Anchor's releases as well.
            await Promise.all([
                queryClient.invalidateQueries({
                    queryKey: updateQueries.notices().queryKey,
                }),
                queryClient.invalidateQueries({ queryKey: nodeQueries.all() }),
            ])
        },
        onError: error => {
            toast.add({
                title: getApiErrorMessage(
                    error,
                    t`Couldn't reach GitHub to check for updates`
                ),
                type: 'error',
            })
        },
    })

    if (isLoading || !status) {
        return <Skeleton className={'rounded-tray h-64'} />
    }

    const summary = updateSummary(status)
    const when = lastChecked(status)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Panel version</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent variant={'rows'} as={'dl'}>
                <CardDetail label={t`Installed`}>
                    <span className={'inline-flex items-center gap-2'}>
                        {summary.mark === 'behind' && (
                            <Badge variant={'warning'}>
                                <Trans>Update available</Trans>
                            </Badge>
                        )}
                        {summary.mark === 'current' && (
                            <span className={'text-faint font-normal'}>
                                <Trans>Up to date</Trans>
                            </span>
                        )}
                        {summary.mark === null && status.latestVersion && (
                            <span className={'text-faint font-normal'}>
                                <Trans>Built from source</Trans>
                            </span>
                        )}
                        {status.currentVersion}
                    </span>
                </CardDetail>
                {/* Redundant when it is the version above. */}
                {status.latestVersion &&
                    status.latestVersion !== status.currentVersion && (
                        <CardDetail label={t`Latest release`}>
                            {releaseLine(status)}
                        </CardDetail>
                    )}
                <CardDetail label={t`Channel`}>
                    {/* 6.0.0-alpha.7 */}
                    {status.currentVersion.includes('-')
                        ? t`Prerelease`
                        : t`Stable`}
                </CardDetail>
                <CardDetail label={t`Source`}>{status.repository}</CardDetail>
            </CardContent>
            <CardFooter>
                <span>
                    {status.checkedAt ? t`Checked ${when}` : t`Not checked yet`}
                </span>
                <span className={'flex items-center gap-2'}>
                    {status.releaseUrl && (
                        <Button
                            variant={
                                status.updateAvailable ? 'default' : 'outline'
                            }
                            asChild
                        >
                            <a
                                href={status.releaseUrl}
                                target={'_blank'}
                                rel={'noreferrer'}
                            >
                                <Trans>Release notes</Trans>
                                <IconExternalLink />
                            </a>
                        </Button>
                    )}
                    <Button
                        variant={status.updateAvailable ? 'outline' : 'default'}
                        onClick={() => check()}
                        loading={isPending}
                        disabled={isPending}
                    >
                        <Trans>Check now</Trans>
                    </Button>
                </span>
            </CardFooter>
        </Card>
    )
}

export default UpdateStatusCard

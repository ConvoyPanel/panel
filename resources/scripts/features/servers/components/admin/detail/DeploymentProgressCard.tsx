import { serverDeploymentQuery } from '@/features/servers/admin/api.ts'
import DeploymentStepRow from '@/features/servers/components/client/Status/DeploymentStepRow.tsx'
import { DeploymentType } from '@/features/servers/types'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { formatDistanceToNowStrict } from 'date-fns'

import { pollUntilNotFound } from '@/lib/query-client.ts'

import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import Skeleton from '@/components/ui/Skeleton'

/** The lifecycles something is under way in, and which deployments that can be. */
const running: Partial<
    Record<ServerLifecycle, [MessageDescriptor, DeploymentType[]]>
> = {
    [ServerLifecycle.Installing]: [
        msg`Installation`,
        [DeploymentType.Install, DeploymentType.Reinstall],
    ],
    [ServerLifecycle.RestoringBackup]: [msg`Restore`, [DeploymentType.Restore]],
    [ServerLifecycle.Migrating]: [msg`Migration`, [DeploymentType.Migrate]],
    [ServerLifecycle.Deleting]: [msg`Deletion`, [DeploymentType.Delete]],
}

export const isDeploying = (lifecycle: ServerLifecycle) => lifecycle in running

/**
 * The steps of what is running on a server, as its owner sees them. The page
 * polls the server, so the overview moves on when it's done; a failure is
 * shown by `DeploymentFailureNotice` in this card's place.
 */
const DeploymentProgressCard = ({ server }: { server: Server }) => {
    const { i18n } = useLingui()
    const { data } = useQuery({
        ...serverDeploymentQuery(server.uuid, server.lifecycle),
        refetchInterval: pollUntilNotFound(2_000),
        refetchOnWindowFocus: true,
    })

    const [title, types] = running[server.lifecycle] ?? []
    if (!title) return null

    const deployment = data && types?.includes(data.type) ? data : undefined
    const steps = [...(deployment?.steps ?? [])].sort(
        (a, b) => a.sequence - b.sequence
    )
    const started = deployment
        ? formatDistanceToNowStrict(deployment.requestedAt)
        : ''

    return (
        <Card>
            <CardHeader>
                <CardTitle>{i18n._(title)}</CardTitle>
                {deployment && (
                    <CardAction
                        className={
                            'text-hint text-muted-foreground tabular-nums'
                        }
                    >
                        <Trans>Started {started} ago</Trans>
                    </CardAction>
                )}
            </CardHeader>
            <CardContent>
                {steps.length > 0 ? (
                    <ol className={'flex flex-col'}>
                        {steps.map((step, index) => (
                            <DeploymentStepRow
                                key={step.id}
                                step={step}
                                isLast={index === steps.length - 1}
                            />
                        ))}
                    </ol>
                ) : (
                    <Skeleton className={'h-5 w-48'} />
                )}
            </CardContent>
        </Card>
    )
}

export default DeploymentProgressCard

import {
    serverDeploymentQuery,
    serverQueries,
} from '@/features/servers/admin/api.ts'
import DeploymentStepRow from '@/features/servers/components/client/Status/DeploymentStepRow.tsx'
import { DeploymentType } from '@/features/servers/types'
import type { Server } from '@/types/server.ts'
import { Trans } from '@lingui/react/macro'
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

/**
 * The steps of a running migration. The server is polled with them, so the
 * overview moves on when it's done; a failure is shown by
 * `DeploymentFailureNotice` in this card's place.
 */
const MigrationProgressCard = ({ server }: { server: Server }) => {
    const { data } = useQuery({
        ...serverDeploymentQuery(server.uuid, server.lifecycle),
        refetchInterval: pollUntilNotFound(2_000),
        refetchOnWindowFocus: true,
    })
    useQuery({
        ...serverQueries.detail(server.id),
        refetchInterval: pollUntilNotFound(5_000),
        refetchOnWindowFocus: true,
    })

    const deployment = data?.type === DeploymentType.Migrate ? data : undefined
    const steps = [...(deployment?.steps ?? [])].sort(
        (a, b) => a.sequence - b.sequence
    )
    const started = deployment
        ? formatDistanceToNowStrict(deployment.requestedAt, {
              addSuffix: true,
          })
        : ''

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Migration</Trans>
                </CardTitle>
                {deployment && (
                    <CardAction
                        className={
                            'text-hint text-muted-foreground tabular-nums'
                        }
                    >
                        <Trans>Started {started}</Trans>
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

export default MigrationProgressCard

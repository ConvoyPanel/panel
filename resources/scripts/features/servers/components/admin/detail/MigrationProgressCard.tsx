import {
    serverDeploymentQuery,
    serverQueries,
} from '@/features/servers/admin/api.ts'
import { useCancelMigration } from '@/features/servers/admin/migration.ts'
import DeploymentStepRow from '@/features/servers/components/client/Status/DeploymentStepRow.tsx'
import { type DeploymentStep, DeploymentType } from '@/features/servers/types'
import type { Server } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { formatDistanceToNowStrict } from 'date-fns'

import { pollUntilNotFound } from '@/lib/query-client.ts'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import Skeleton from '@/components/ui/Skeleton'
import { toast } from '@/components/ui/Toast'

/** Why nothing happens, and what Convoy does if that goes on. */
const NodeWaitNotice = ({
    wait,
}: {
    wait: NonNullable<DeploymentStep['wait']>
}) => {
    const { t } = useLingui()
    const node = wait.node === null ? t`The node` : isolate(wait.node)
    const duration = formatDistanceToNowStrict(wait.since)
    const minutes = wait.undoneAfterMinutes

    return (
        <Alert variant={'warning'}>
            <AlertDescription>
                <Trans>
                    {node} hasn't answered for {duration}.
                </Trans>{' '}
                {minutes !== null && (
                    <Plural
                        value={minutes}
                        one={'The migration is undone after # minute.'}
                        other={'The migration is undone after # minutes.'}
                    />
                )}
            </AlertDescription>
        </Alert>
    )
}

/**
 * The steps of a running migration. The server is polled with them, so the
 * overview moves on when it's done; a failure is shown by
 * `DeploymentFailureNotice` in this card's place.
 */
const MigrationProgressCard = ({ server }: { server: Server }) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(store => store.confirm)
    const cancellation = useCancelMigration()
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
        ? formatDistanceToNowStrict(deployment.requestedAt)
        : ''

    const wait = steps.find(step => step.wait)?.wait

    const handleCancel = async () => {
        const ok = await confirm({
            title: t`Cancel this migration?`,
            description: t`The server stays on its node, and starts again there if it was running. What was already copied is deleted.`,
            confirmText: t`Cancel migration`,
            cancelText: t`Keep migrating`,
            confirmButton: { variant: 'destructive' },
        })
        if (!ok) return

        cancellation.mutate(server.uuid, {
            onError: e =>
                toast.add({
                    title: getApiErrorMessage(
                        e,
                        t`Couldn't cancel the migration`
                    ),
                    type: 'error',
                }),
        })
    }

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
                        <Trans>Started {started} ago</Trans>
                    </CardAction>
                )}
            </CardHeader>
            <CardContent className={'flex flex-col gap-3'}>
                {wait && <NodeWaitNotice wait={wait} />}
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
            {(deployment?.isCancelable || deployment?.isCanceling) && (
                <CardFooter>
                    <Button
                        variant={'outline'}
                        loading={
                            cancellation.isPending || deployment.isCanceling
                        }
                        onClick={handleCancel}
                    >
                        <Trans>Cancel migration</Trans>
                    </Button>
                </CardFooter>
            )}
        </Card>
    )
}

export default MigrationProgressCard

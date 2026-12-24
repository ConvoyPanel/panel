import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    serverDeploymentQuery,
    serverQueries,
} from '@/features/servers/admin/api.ts'
import { useCancelMigration } from '@/features/servers/admin/migration.ts'
import DeploymentStepRow from '@/features/servers/components/client/Status/DeploymentStepRow.tsx'
import RebuildCancellation from '@/features/servers/components/client/Status/RebuildCancellation.tsx'
import { type DeploymentStep, DeploymentType } from '@/features/servers/types'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { formatDistanceToNowStrict } from 'date-fns'

import { pollUntilNotFound } from '@/lib/query-client.ts'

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
import { NoticeLine } from '@/components/ui/Notice'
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
        <NoticeLine>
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
        </NoticeLine>
    )
}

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
    const { t, i18n } = useLingui()
    const confirm = useConfirmationStore(store => store.confirm)
    const queryClient = useQueryClient()
    const cancellation = useCancelMigration()
    const canManage = useAdminPermission('servers.manage')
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
        ? formatDistanceToNowStrict(deployment.requestedAt, { addSuffix: true })
        : ''

    const wait = steps.find(step => step.wait)?.wait
    const isMigrationCancelable =
        canManage &&
        deployment?.type === DeploymentType.Migrate &&
        (deployment.isCancelable || deployment.isCanceling)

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
                <CardTitle>{i18n._(title)}</CardTitle>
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
                {canManage && (
                    <RebuildCancellation
                        server={server}
                        deployment={deployment}
                        onSettled={() =>
                            queryClient.invalidateQueries({
                                queryKey: serverQueries.all(),
                            })
                        }
                    />
                )}
            </CardContent>
            {isMigrationCancelable && (
                <CardFooter>
                    <Button
                        variant={'outline'}
                        loading={
                            cancellation.isPending || deployment?.isCanceling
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

export default DeploymentProgressCard

import { imageLabel as labelImage } from '@/features/images/label.ts'
import ServerHeading from '@/features/servers/components/client/Overview/ServerHeading.tsx'
import NodeUnreachableNotice from '@/features/servers/components/notices/NodeUnreachableNotice.tsx'
import usePowerActions from '@/features/servers/components/power/use-power-actions.ts'
import {
    sendPowerCommand,
    serverQueries,
    useImageGroups,
    useServer,
    useServerDeployment,
} from '@/features/servers/detail/api.ts'
import {
    Deployment,
    DeploymentStatus,
    DeploymentStep,
    DeploymentType,
    ProgressMode,
} from '@/features/servers/types'
import { Server } from '@/types/server'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { IconAlertTriangle, IconChevronRight } from '@tabler/icons-react'
import { useQueryClient } from '@tanstack/react-query'
import byteSize from 'byte-size'
import { formatDistanceToNowStrict } from 'date-fns'
import { useEffect, useMemo, useRef, useState } from 'react'

import { pollUntilNotFound } from '@/lib/query-client.ts'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { LinearProgressBar } from '@/components/ui/Progress'
import Skeleton from '@/components/ui/Skeleton'

import DeploymentStepRow, {
    formatStepDuration,
    stepFailedLabel,
    stepIsBytes,
    stepLabel,
} from './DeploymentStepRow.tsx'
import RebuildCancellation from './RebuildCancellation.tsx'
import RetryInstallation from './RetryInstallation.tsx'
import StepFailure from './StepFailure.tsx'
import announceRestore from './announce-restore.ts'

/** Seconds a shutdown may take before it can be cut short. */
const LONG_WAIT_SECONDS = 30

interface InstallingServerProps {
    server?: Server
}

const bytes = (value: number) => byteSize(value, { units: 'iec' }).toString()

const InstallingServer = ({ server }: InstallingServerProps) => {
    const { t } = useLingui()
    const { data: fetchedDeployment } = useServerDeployment(server?.uuid, {
        refetchInterval:
            server?.lifecycle === 'install_failed'
                ? false
                : pollUntilNotFound(250),
        // React Query skips interval refetches while the document is hidden,
        // and this app turns `refetchOnWindowFocus` off globally — so a tab
        // left on this screen stops polling the moment you switch away and has
        // nothing to bring it back when you return. An install outlasts most
        // people's attention, so both queries below opt back in.
        refetchOnWindowFocus: true,
    })
    // Cached from the rebuild page in the common case. The deployment carries
    // the image but not its group, so the family name is recovered by
    // finding the group that lists this image.
    const { data: imageGroups } = useImageGroups(server?.uuid)
    const queryClient = useQueryClient()

    /**
     * The server record is what decides when this screen goes away, so poll it
     * for as long as the screen is up. A second observer on the same query is
     * all this is: the layout above reads the same cache entry and swaps the
     * screen out on its own once the lifecycle moves off `installing`, and the
     * polling stops with the unmount.
     *
     * This used to be an effect keyed on `[deployment, lifecycle]` that
     * invalidated the record whenever the deployment came back null. Both of
     * those settle: the endpoint 204s (null) the moment nothing is active, and
     * the lifecycle it is waiting on is exactly the thing that cannot change
     * without a refetch — so the effect fired once, learned nothing, and never
     * ran again. That is what stranded this screen after the install had
     * already finished, and what left it on "Fetching progress…" when the
     * deployment row was still inside the reinstall request's transaction.
     */
    useServer(server?.uuid, {
        refetchInterval: pollUntilNotFound(2_000),
        refetchOnWindowFocus: true,
    })

    const refetchServer = () => {
        if (server?.uuid) {
            queryClient.invalidateQueries({
                queryKey: serverQueries.detail(server.uuid).queryKey,
            })
        }
    }

    /**
     * The endpoint answers with the server's last deployment, and so does the
     * cache, which can still be the one before this: a second rebuild opened on
     * the first one's "All steps finished". A finished deployment is only this
     * screen's own when it was seen running here. The finish itself is worth
     * showing, for the moment until the server's record has moved on.
     */
    const isFailed = server?.lifecycle === 'install_failed'
    const seen = useRef<Deployment | null>(null)
    const isUnderWay =
        fetchedDeployment?.status === DeploymentStatus.Pending ||
        fetchedDeployment?.status === DeploymentStatus.Running
    if (
        fetchedDeployment &&
        (isUnderWay || isFailed || seen.current?.id === fetchedDeployment.id)
    ) {
        seen.current = fetchedDeployment
    }
    const deployment = seen.current

    /**
     * The deployment and the server's `lifecycle` are written in one
     * transaction, so a finished deployment is word that the lifecycle has
     * moved. What the overview opens with is loaded first, so that it doesn't
     * follow the finished screen with a flash of placeholders.
     */
    const isFinished =
        deployment !== null && (!fetchedDeployment || !isUnderWay)
    useEffect(() => {
        if (!isFinished || !server?.uuid) return

        if (
            deployment.type === DeploymentType.Restore &&
            deployment.status === DeploymentStatus.Completed
        ) {
            announceRestore(server.name, deployment)
        }

        void Promise.allSettled([
            queryClient.prefetchQuery(serverQueries.state(server.uuid)),
            queryClient.prefetchQuery(serverQueries.addresses(server.uuid)),
        ]).then(refetchServer)
    }, [isFinished])

    // Only ticks while a step is running, and only to age the "for 4.2s" line —
    // the steps themselves are repainted by the 250ms deployment poll.
    const [now, setNow] = useState(new Date())

    const steps = useMemo(
        () =>
            [...(deployment?.steps ?? [])].sort(
                (a, b) => a.sequence - b.sequence
            ),
        [deployment]
    )

    const runningStep = steps.find(
        step => step.status === DeploymentStatus.Running
    )
    const failedStep = steps.find(
        step => step.status === DeploymentStatus.Failed
    )
    const completedCount = steps.filter(
        step => step.status === DeploymentStatus.Completed
    ).length

    useEffect(() => {
        if (!runningStep) return

        const interval = setInterval(() => setNow(new Date()), 100)

        return () => clearInterval(interval)
    }, [!runningStep])

    // Once it's off, by itself or by force, the restore goes on.
    const canForceOff =
        runningStep?.name === 'shut-down-vm' &&
        !!runningStep.startedAt &&
        now.getTime() - runningStep.startedAt.getTime() >
            LONG_WAIT_SECONDS * 1000 &&
        server?.permissions.includes('power.kill')
    const sendPower = usePowerActions({
        name: server?.name ?? '',
        state: undefined,
        send: async action => {
            if (server) await sendPowerCommand(server.uuid, action)
        },
    })

    const canInstall = server?.permissions.includes('settings.reinstall')
    const isMigrating = server?.lifecycle === 'migrating'
    const isDeleting = server?.lifecycle === 'deleting'
    const isRestoring = server?.lifecycle === 'restoring_backup'

    const imageName = deployment?.image?.name
    const imageFamily = imageGroups?.find(group =>
        group.definitions?.some(image => image.uuid === deployment?.image?.uuid)
    )?.name
    const imageLabel = imageName
        ? isolate(labelImage(imageFamily, imageName))
        : null

    const title = () => {
        if (isDeleting) return t`Deleting server`
        if (isRestoring && deployment?.backupName) {
            const backup = isolate(deployment.backupName)

            return t`Restoring from ${backup}`
        }
        if (isRestoring) return t`Restoring backup`
        if (isMigrating) return t`Moving server to another node`
        if (isFailed && deployment?.type === DeploymentType.Restore)
            return t`Restore failed`
        if (isFailed)
            return imageLabel
                ? t`Could not install ${imageLabel}`
                : t`Installation failed`
        return imageLabel ? t`Installing ${imageLabel}` : t`Installing server`
    }

    // The condition pill beside the name: work in progress is info, a
    // failure is danger, as on the admin overview.
    const condition: [string, 'info' | 'danger'] = isDeleting
        ? [t`Deleting`, 'info']
        : isRestoring
          ? [t`Restoring backup`, 'info']
          : isMigrating
            ? [t`Migrating`, 'info']
            : isFailed
              ? [t`Install failed`, 'danger']
              : [t`Installing`, 'info']

    const started =
        !isFailed && deployment?.requestedAt
            ? formatDistanceToNowStrict(deployment.requestedAt, {
                  addSuffix: true,
              })
            : null

    // Derived, not a field: finished steps plus how far the running one has
    // got. An indeterminate step contributes nothing until it completes — a
    // bar that invents a position is worse than one that waits.
    const stepFraction = (step?: DeploymentStep) =>
        step &&
        step.progressMode === ProgressMode.Determinate &&
        step.progressTotal > 0
            ? step.progressCurrent / step.progressTotal
            : 0

    const overallPercent = steps.length
        ? Math.floor(
              ((completedCount + stepFraction(runningStep)) / steps.length) *
                  100
          )
        : 0

    // The headline reads the running step where there is one, the step that
    // stopped everything where one did, and otherwise the next step up — the
    // chain is queued but the node has not started on it, which is where every
    // install begins and where it read "Finishing up" before.
    const allComplete = steps.length > 0 && completedCount === steps.length
    const headlineStep =
        runningStep ??
        failedStep ??
        steps.find(step => step.status === DeploymentStatus.Pending)
    // One number for the whole run. The running step's own is in the list, and
    // its bytes are under this: switching between the two made it jump back.
    const headlinePercent = isFailed ? t`Failed` : `${overallPercent}%`

    const headlineDetail = () => {
        if (isFailed) return t`Nothing after this step ran`
        if (allComplete && isMigrating) return t`Finishing up`
        if (allComplete)
            return deployment?.shouldStartOnCompletion
                ? t`Starting the server`
                : t`The server is ready and stays powered off`
        if (!runningStep) return t`Waiting for the node to pick it up`
        if (runningStep.wait)
            return t`The node isn't answering. Convoy is waiting for it.`
        if (
            runningStep.progressTotal > 0 &&
            stepIsBytes(runningStep.name) &&
            runningStep.progressMode === ProgressMode.Determinate
        ) {
            const current = bytes(runningStep.progressCurrent)
            const total = bytes(runningStep.progressTotal)

            return t`${current} of ${total}`
        }
        if (runningStep.name === 'shut-down-vm')
            return t`It gets up to 5 minutes. Nothing is restored if it's still running then.`
        if (runningStep.startedAt) {
            const duration = formatStepDuration(runningStep.startedAt, now)

            return t`Running for ${duration}`
        }
        return null
    }

    const remaining = headlineStep
        ? steps.length - steps.indexOf(headlineStep) - 1
        : 0

    const stepCount = steps.length

    return (
        <>
            <ServerHeading
                name={server?.name}
                hostname={server?.hostname}
                state={undefined}
                hideState
                conditions={
                    <Badge variant={condition[1]}>{condition[0]}</Badge>
                }
            />
            {server?.isNodeUnreachable && <NodeUnreachableNotice />}
            <Card>
                <CardHeader>
                    <CardTitle>{title()}</CardTitle>
                    {started && (
                        <CardAction
                            className={
                                // Under the title on a phone, where the two
                                // don't fit next to each other.
                                'text-hint text-muted-foreground tabular-nums max-sm:col-start-1 max-sm:row-span-1 max-sm:row-start-2 max-sm:my-0 max-sm:justify-self-start'
                            }
                        >
                            <Trans>Started {started}</Trans>
                        </CardAction>
                    )}
                </CardHeader>

                <CardContent className={'flex flex-col gap-4'}>
                    {isFailed && (
                        <Alert variant={'destructive'}>
                            <IconAlertTriangle className={'size-4'} />
                            <AlertTitle>
                                {failedStep
                                    ? stepFailedLabel(failedStep.name)
                                    : t`The installation failed`}
                            </AlertTitle>
                            <AlertDescription>
                                <StepFailure step={failedStep}>
                                    {canInstall ? (
                                        <Trans>
                                            Try again below. If it fails again,
                                            contact your provider.
                                        </Trans>
                                    ) : (
                                        <Trans>
                                            The server's owner can try again.
                                        </Trans>
                                    )}
                                </StepFailure>
                            </AlertDescription>
                        </Alert>
                    )}

                    {steps.length > 0 && (
                        <>
                            <div className={'flex flex-col gap-3'}>
                                <div
                                    className={
                                        'flex items-baseline justify-between gap-4'
                                    }
                                >
                                    <span className={'font-medium'}>
                                        {allComplete
                                            ? t`All steps finished`
                                            : headlineStep
                                              ? stepLabel(headlineStep.name)
                                              : t`Finishing up`}
                                    </span>
                                    <span
                                        className={cn(
                                            'text-figure tabular-nums',
                                            isFailed
                                                ? 'text-danger-text'
                                                : 'text-foreground'
                                        )}
                                    >
                                        {headlinePercent}
                                    </span>
                                </div>

                                {/* One pip per step: the shape of the run at a
                                    glance, without reading the list. */}
                                <div className={'flex items-center gap-1.5'}>
                                    {steps.map(step => (
                                        <LinearProgressBar
                                            key={step.id}
                                            value={
                                                step.status ===
                                                    DeploymentStatus.Completed ||
                                                step.status ===
                                                    DeploymentStatus.Failed
                                                    ? 100
                                                    : Math.round(
                                                          stepFraction(step) *
                                                              100
                                                      )
                                            }
                                            className={'bg-muted h-1 flex-1'}
                                            indicatorClassName={cn(
                                                step.status ===
                                                    DeploymentStatus.Completed &&
                                                    'bg-success',
                                                step.status ===
                                                    DeploymentStatus.Failed &&
                                                    'bg-destructive'
                                            )}
                                        />
                                    ))}
                                </div>

                                <div
                                    className={
                                        'text-muted-foreground flex flex-wrap justify-between gap-x-4 text-sm tabular-nums'
                                    }
                                >
                                    <span>{headlineDetail()}</span>
                                    {/* Only a claim about what is left when
                                        something is actually left. */}
                                    {!allComplete && (
                                        <span>
                                            {remaining === 0 ? (
                                                <Trans>Last step</Trans>
                                            ) : (
                                                <Plural
                                                    value={remaining}
                                                    one={'# step after this'}
                                                    other={'# steps after this'}
                                                />
                                            )}
                                        </span>
                                    )}
                                </div>
                                {canForceOff && (
                                    <Button
                                        variant={'outline'}
                                        size={'sm'}
                                        className={'self-start'}
                                        onClick={() => sendPower('kill')}
                                    >
                                        <Trans>Force off</Trans>
                                    </Button>
                                )}
                            </div>

                            {server && (
                                <RebuildCancellation
                                    server={server}
                                    deployment={deployment}
                                />
                            )}

                            <details
                                className={'group/steps border-t pt-3'}
                                open={isFailed}
                            >
                                <summary
                                    className={
                                        'text-muted-foreground hover:text-foreground flex cursor-pointer list-none items-center gap-1 text-sm [&::-webkit-details-marker]:hidden'
                                    }
                                >
                                    <IconChevronRight
                                        className={
                                            'size-3.5 transition-transform group-open/steps:rotate-90'
                                        }
                                    />
                                    <Plural
                                        value={stepCount}
                                        one={'# step'}
                                        other={'All # steps'}
                                    />
                                </summary>
                                <ol className={'flex flex-col pt-2'}>
                                    {steps.map((step, index) => (
                                        <DeploymentStepRow
                                            key={step.id}
                                            step={step}
                                            isLast={index === steps.length - 1}
                                        />
                                    ))}
                                </ol>
                            </details>
                        </>
                    )}

                    {/* Nothing to report yet: the deployment row is still
                        inside the reinstall request's transaction, or the node
                        has not picked the chain up. Hold the loaded card's
                        shape rather than collapsing to a line of gray text, so
                        the first step landing changes the contents and not the
                        layout. The sliver crosses the whole row — one pass
                        over four segments, since the real step count is one of
                        the things not known yet. */}
                    {steps.length === 0 && (
                        <div className={'flex flex-col gap-3'}>
                            <div
                                className={
                                    'flex items-center justify-between gap-4'
                                }
                            >
                                <Skeleton className={'h-5 w-36'} />
                                <Skeleton className={'h-5 w-10'} />
                            </div>
                            <div
                                className={'relative flex items-center gap-1.5'}
                            >
                                {[0, 1, 2, 3].map(index => (
                                    <span
                                        key={index}
                                        className={
                                            'bg-muted h-1 flex-1 rounded-full'
                                        }
                                    />
                                ))}
                                {/* Full-row layer so the mask's percentages
                                    resolve against the row, and so the sliver
                                    inside it travels the whole way at one
                                    width while the gaps stay gaps. */}
                                <span
                                    aria-hidden
                                    className={
                                        'pip-sweep-mask pointer-events-none absolute inset-0 overflow-hidden'
                                    }
                                >
                                    <span
                                        className={
                                            'bg-info-text animate-pip-sweep absolute top-0 h-1 w-[20%] rounded-full'
                                        }
                                    />
                                </span>
                            </div>
                            <div
                                className={
                                    'flex items-center justify-between gap-4'
                                }
                            >
                                <Skeleton className={'h-3.5 w-28'} />
                                <Skeleton className={'h-3.5 w-20'} />
                            </div>
                        </div>
                    )}
                </CardContent>
            </Card>

            {isFailed && server && (
                <RetryInstallation server={server} deployment={deployment} />
            )}
        </>
    )
}

export default InstallingServer

import Can from '@/features/auth/components/Can.tsx'
import { serverDeploymentQuery } from '@/features/servers/admin/api.ts'
import { useDismissMigrationFailure } from '@/features/servers/admin/migration.ts'
import ApplySettingsButton from '@/features/servers/components/admin/detail/ApplySettingsButton.tsx'
import ResumeMigrationButton from '@/features/servers/components/admin/detail/ResumeMigrationButton.tsx'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import { stepFailedLabel } from '@/features/servers/components/client/Status/DeploymentStepRow.tsx'
import StepFailure from '@/features/servers/components/client/Status/StepFailure.tsx'
import {
    describePendingNetwork,
    describeServerFlag,
} from '@/features/servers/flag-copy.ts'
import { hasRebuildJustFailed } from '@/features/servers/lifecycle.ts'
import { DeploymentStatus, DeploymentType } from '@/features/servers/types'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'
import { formatDistanceToNowStrict } from 'date-fns'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

const titles: Record<DeploymentType, MessageDescriptor> = {
    [DeploymentType.Install]: msg`Install failed`,
    [DeploymentType.Reinstall]: msg`Rebuild failed`,
    [DeploymentType.Import]: msg`Install failed`,
    [DeploymentType.Migrate]: msg`Migration failed`,
    [DeploymentType.Delete]: msg`Deletion failed`,
    [DeploymentType.Restore]: msg`Restore failed`,
}

/**
 * The server's last deployment, when it failed: the step, why, and what the
 * node said. It stays until the next one, or a day when the server goes on as
 * it was. A failed migration can also be
 * dismissed, since the server is still usable and may need nothing else. One
 * that failed on its new node can go on from here, a restore whose settings
 * weren't applied can be finished, and so can a failed deletion, and a failed
 * install on the owner's page.
 */
const DeploymentFailureNotice = ({ server }: { server: Server }) => {
    const { t, i18n } = useLingui()
    const { data: deployment } = useQuery(
        serverDeploymentQuery(server.uuid, server.lifecycle)
    )

    const dismissal = useDismissMigrationFailure()
    const deletion = useServerDeletion()

    if (deployment?.status !== DeploymentStatus.Failed) return null

    // Back to choosing a system, so what failed before is over.
    if (server.lifecycle === ServerLifecycle.DeferredOsSelection) return null

    if (
        deployment.type === DeploymentType.Reinstall &&
        server.lifecycle === ServerLifecycle.Ready &&
        !hasRebuildJustFailed(deployment)
    )
        return null

    const isMigration = deployment.type === DeploymentType.Migrate
    const isUnfinishedRestore = server.flagReason === 'restore_incomplete'

    if (isMigration && server.lifecycle !== ServerLifecycle.MigrationFailed)
        return null

    // The last one: a migration goes on without knowing whether the old VM was
    // deleted.
    const step = deployment.steps
        .filter(step => step.status === DeploymentStatus.Failed)
        .at(-1)
    const node = isolate(server.node?.displayName ?? '')
    const when = deployment.completedAt
        ? formatDistanceToNowStrict(deployment.completedAt, { addSuffix: true })
        : null

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>
                {step?.name === 'apply-settings' ? (
                    <Trans>Restore not finished</Trans>
                ) : (
                    i18n._(titles[deployment.type])
                )}
            </AlertTitle>
            <AlertDescription>
                {step && (
                    <p>
                        {stepFailedLabel(step.name)}
                        {when && ` · ${when}`}
                    </p>
                )}
                <StepFailure step={step} />
                {isMigration && server.isNetworkPending && (
                    <p>{describePendingNetwork(server)}</p>
                )}
                {server.isSwitchPending && (
                    <p>
                        <Trans>
                            The VM is on the new node already, but Convoy
                            couldn't switch the server over to it. It can't be
                            started until that's done.
                        </Trans>
                    </p>
                )}
                {deployment.isResumable && step?.name === 'start-vm' && (
                    <p>
                        <Trans>
                            The server is on {node} now. It only has to be
                            started.
                        </Trans>
                    </p>
                )}
                {deployment.type === DeploymentType.Reinstall &&
                    server.lifecycle === ServerLifecycle.Ready && (
                        <p>
                            <Trans>
                                The server wasn't changed. It still has the
                                system it had.
                            </Trans>
                        </p>
                    )}
                {isUnfinishedRestore && (
                    <p>
                        {describeServerFlag(
                            'restore_incomplete',
                            server.flagProperties
                        )}
                    </p>
                )}
            </AlertDescription>
            <Can permission='servers.manage'>
                {isUnfinishedRestore && (
                    <AlertAction>
                        <ApplySettingsButton uuid={server.uuid} />
                    </AlertAction>
                )}
                {server.lifecycle === ServerLifecycle.InstallFailed && (
                    <AlertAction>
                        <Button variant={'outline'} size={'sm'} asChild>
                            <Link
                                to={'/servers/$serverUuid'}
                                params={{ serverUuid: server.uuid }}
                            >
                                <Trans>Try again</Trans>
                            </Link>
                        </Button>
                    </AlertAction>
                )}
                {server.lifecycle === ServerLifecycle.DeletionFailed && (
                    <AlertAction>
                        <Button
                            variant={'outline'}
                            size={'sm'}
                            onClick={() => deletion.requestDelete(server)}
                        >
                            <Trans>Try again</Trans>
                        </Button>
                        {deletion.dialog}
                    </AlertAction>
                )}
                {isMigration && (
                    <AlertAction>
                        {deployment.isResumable && (
                            <ResumeMigrationButton uuid={server.uuid} />
                        )}
                        {/* Convoy still has the server on the node it left, so there is
                        nothing to dismiss: the API refuses that too. */}
                        {!server.isSwitchPending && (
                            <Button
                                variant={'outline'}
                                size={'sm'}
                                loading={dismissal.isPending}
                                onClick={() =>
                                    dismissal.mutate(server.uuid, {
                                        onError: e =>
                                            toast.add({
                                                title: t`Couldn't dismiss the failure`,
                                                description:
                                                    getApiErrorReason(e),
                                                type: 'error',
                                            }),
                                    })
                                }
                            >
                                <Trans>Dismiss</Trans>
                            </Button>
                        )}
                    </AlertAction>
                )}
            </Can>
        </Alert>
    )
}

export default DeploymentFailureNotice

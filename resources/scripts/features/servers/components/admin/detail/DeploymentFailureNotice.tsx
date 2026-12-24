import {
    serverDeploymentQuery,
    useApplyRestoredSettings,
} from '@/features/servers/admin/api.ts'
import { useDismissMigrationFailure } from '@/features/servers/admin/migration.ts'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import { stepFailedLabel } from '@/features/servers/components/client/Status/DeploymentStepRow.tsx'
import StepFailure from '@/features/servers/components/client/Status/StepFailure.tsx'
import { hasRebuildJustFailed } from '@/features/servers/lifecycle.ts'
import { DeploymentStatus, DeploymentType } from '@/features/servers/types'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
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
 * dismissed, since the server is still usable and may need nothing else, and a
 * restore whose settings weren't applied can be finished from here. So can a
 * failed deletion, and a failed install on the owner's page.
 */
const DeploymentFailureNotice = ({ server }: { server: Server }) => {
    const { t, i18n } = useLingui()
    const { data: deployment } = useQuery(
        serverDeploymentQuery(server.uuid, server.lifecycle)
    )

    const dismissal = useDismissMigrationFailure()
    const settings = useApplyRestoredSettings()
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

    if (isMigration && server.lifecycle !== ServerLifecycle.MigrationFailed)
        return null

    const step = deployment.steps.find(
        step => step.status === DeploymentStatus.Failed
    )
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
                {deployment.type === DeploymentType.Reinstall &&
                    server.lifecycle === ServerLifecycle.Ready && (
                        <p>
                            <Trans>
                                The server wasn't changed. It still has the
                                system it had.
                            </Trans>
                        </p>
                    )}
            </AlertDescription>
            {server.flagReason === 'restore_incomplete' && (
                <AlertAction>
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        loading={settings.isPending}
                        onClick={() =>
                            settings.mutate(server.uuid, {
                                onError: e =>
                                    toast.add({
                                        title: getApiErrorMessage(
                                            e,
                                            t`Couldn't apply the settings`
                                        ),
                                        type: 'error',
                                    }),
                            })
                        }
                    >
                        <Trans>Apply settings again</Trans>
                    </Button>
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
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        loading={dismissal.isPending}
                        onClick={() =>
                            dismissal.mutate(server.uuid, {
                                onError: () =>
                                    toast.add({
                                        title: t`Couldn't dismiss the failure`,
                                        type: 'error',
                                    }),
                            })
                        }
                    >
                        <Trans>Dismiss</Trans>
                    </Button>
                </AlertAction>
            )}
        </Alert>
    )
}

export default DeploymentFailureNotice

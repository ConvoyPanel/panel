import { serverDeploymentQuery } from '@/features/servers/admin/api.ts'
import { useDismissMigrationFailure } from '@/features/servers/admin/migration.ts'
import ApplySettingsButton from '@/features/servers/components/admin/detail/ApplySettingsButton.tsx'
import { stepFailedLabel } from '@/features/servers/components/client/Status/DeploymentStepRow.tsx'
import StepFailure from '@/features/servers/components/client/Status/StepFailure.tsx'
import { describeServerFlag } from '@/features/servers/flag-copy.ts'
import { DeploymentStatus, DeploymentType } from '@/features/servers/types'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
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
 * node said. It stays until the next one. A failed migration can also be
 * dismissed, since the server is still usable and may need nothing else, and a
 * restore whose settings weren't applied can be finished from here.
 */
const DeploymentFailureNotice = ({ server }: { server: Server }) => {
    const { t, i18n } = useLingui()
    const { data: deployment } = useQuery(
        serverDeploymentQuery(server.uuid, server.lifecycle)
    )

    const dismissal = useDismissMigrationFailure()

    if (deployment?.status !== DeploymentStatus.Failed) return null

    const isMigration = deployment.type === DeploymentType.Migrate
    const isUnfinishedRestore = server.flagReason === 'restore_incomplete'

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
                {isUnfinishedRestore && (
                    <p>
                        {describeServerFlag(
                            'restore_incomplete',
                            server.flagProperties
                        )}
                    </p>
                )}
            </AlertDescription>
            {isUnfinishedRestore && (
                <AlertAction>
                    <ApplySettingsButton uuid={server.uuid} />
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
                                onError: e =>
                                    toast.add({
                                        title: t`Couldn't dismiss the failure`,
                                        description: getApiErrorReason(e),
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

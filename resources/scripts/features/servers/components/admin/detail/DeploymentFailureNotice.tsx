import { serverDeploymentQuery } from '@/features/servers/admin/api.ts'
import { stepFailedLabel } from '@/features/servers/components/client/Status/DeploymentStepRow.tsx'
import StepFailure from '@/features/servers/components/client/Status/StepFailure.tsx'
import { DeploymentStatus, DeploymentType } from '@/features/servers/types'
import type { Server } from '@/types/server.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { formatDistanceToNowStrict } from 'date-fns'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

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
 * node said. It stays until the next one, so a migration that was rolled
 * back still says why the server didn't move.
 */
const DeploymentFailureNotice = ({ server }: { server: Server }) => {
    const { i18n } = useLingui()
    const { data: deployment } = useQuery(
        serverDeploymentQuery(server.uuid, server.lifecycle)
    )

    if (deployment?.status !== DeploymentStatus.Failed) return null

    const step = deployment.steps.find(
        step => step.status === DeploymentStatus.Failed
    )
    const when = deployment.completedAt
        ? formatDistanceToNowStrict(deployment.completedAt, { addSuffix: true })
        : null

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>{i18n._(titles[deployment.type])}</AlertTitle>
            <AlertDescription>
                {step && (
                    <p>
                        {stepFailedLabel(step.name)}
                        {when && ` · ${when}`}
                    </p>
                )}
                <StepFailure step={step} />
            </AlertDescription>
        </Alert>
    )
}

export default DeploymentFailureNotice

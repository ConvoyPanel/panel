import { serverDeploymentQuery } from '@/features/servers/admin/api.ts'
import { stepLabel } from '@/features/servers/components/client/Status/DeploymentStepRow.tsx'
import StepFailure from '@/features/servers/components/client/Status/StepFailure.tsx'
import { DeploymentStatus, DeploymentType } from '@/features/servers/types'
import type { Server } from '@/types/server.ts'
import { useQuery } from '@tanstack/react-query'
import { formatDistanceToNowStrict } from 'date-fns'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

const titles: Record<DeploymentType, string> = {
    [DeploymentType.Install]: 'Install failed',
    [DeploymentType.Reinstall]: 'Rebuild failed',
    [DeploymentType.Import]: 'Install failed',
    [DeploymentType.Migrate]: 'Migration failed',
    [DeploymentType.Delete]: 'Deletion failed',
    [DeploymentType.Restore]: 'Restore failed',
}

/**
 * The server's last deployment, when it failed: the step, why, and what the
 * node said. It stays until the next one, so a migration that was rolled
 * back still says why the server didn't move.
 */
const DeploymentFailureNotice = ({ server }: { server: Server }) => {
    const { data: deployment } = useQuery(
        serverDeploymentQuery(server.uuid, server.lifecycle)
    )

    if (deployment?.status !== DeploymentStatus.Failed) return null

    const step = deployment.steps.find(
        step => step.status === DeploymentStatus.Failed
    )
    const when = deployment.completedAt
        ? ` ${formatDistanceToNowStrict(deployment.completedAt)} ago`
        : ''

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>{titles[deployment.type]}</AlertTitle>
            <AlertDescription>
                {step && (
                    <p>
                        {stepLabel(step.name)} failed{when}.
                    </p>
                )}
                <StepFailure step={step} />
            </AlertDescription>
        </Alert>
    )
}

export default DeploymentFailureNotice

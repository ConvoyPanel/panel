import StepFailure from '@/features/servers/components/client/Status/StepFailure.tsx'
import { useServerDeployment } from '@/features/servers/detail/api.ts'
import { DeploymentStatus, DeploymentType } from '@/features/servers/types'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

/**
 * A restore that failed, on the pages the restore screen gives way to. It
 * stays until the next restore, rebuild or other deployment, because a
 * restore can fail after it replaced the disks.
 */
const RestoreFailureNotice = () => {
    // Read again on every mount: this mounts as the restore screen goes, and
    // a copy from before the restore would say nothing about it.
    const { data: deployment } = useServerDeployment(undefined, {
        refetchOnMount: 'always',
    })

    if (
        deployment?.type !== DeploymentType.Restore ||
        deployment.status !== DeploymentStatus.Failed
    ) {
        return null
    }

    const step = deployment.steps.find(
        step => step.status === DeploymentStatus.Failed
    )

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>
                {step?.name === 'apply-settings'
                    ? 'Restore not finished'
                    : 'Restore failed'}
            </AlertTitle>
            <AlertDescription>
                <StepFailure step={step} />
            </AlertDescription>
        </Alert>
    )
}

export default RestoreFailureNotice

import StepFailure from '@/features/servers/components/client/Status/StepFailure.tsx'
import { useServerDeployment } from '@/features/servers/detail/api.ts'
import { DeploymentStatus, DeploymentType } from '@/features/servers/types'
import { isolate } from '@/utils/bidi.ts'
import { useLingui } from '@lingui/react/macro'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

/**
 * A rebuild that failed before it touched the server, which goes on as it was.
 * It stays until the next rebuild or other deployment.
 */
const RebuildFailureNotice = () => {
    const { t } = useLingui()
    // Read again on every mount: this mounts as the progress screen goes, and
    // a copy from before the rebuild would say nothing about it.
    const { data: deployment } = useServerDeployment(undefined, {
        refetchOnMount: 'always',
    })

    if (
        deployment?.type !== DeploymentType.Reinstall ||
        deployment.status !== DeploymentStatus.Failed
    ) {
        return null
    }

    const step = deployment.steps.find(
        step => step.status === DeploymentStatus.Failed
    )
    const image = deployment.image && isolate(deployment.image.name)

    return (
        <Alert variant={'warning'}>
            <AlertTitle>
                {!image
                    ? t`The rebuild failed. Your server wasn't changed.`
                    : step?.name === 'fetch-image'
                      ? t`${image} couldn't be downloaded. Your server wasn't changed.`
                      : t`${image} couldn't be installed. Your server wasn't changed.`}
            </AlertTitle>
            <AlertDescription>
                <StepFailure step={step} />
            </AlertDescription>
        </Alert>
    )
}

export default RebuildFailureNotice

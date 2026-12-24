import { imageLabel } from '@/features/images/label.ts'
import StepFailure from '@/features/servers/components/client/Status/StepFailure.tsx'
import {
    useImageGroups,
    useServerDeployment,
} from '@/features/servers/detail/api.ts'
import { hasRebuildJustFailed } from '@/features/servers/lifecycle.ts'
import { DeploymentStatus } from '@/features/servers/types'
import type { Server } from '@/types/server'
import { isolate } from '@/utils/bidi.ts'
import { useLingui } from '@lingui/react/macro'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

/**
 * A rebuild that failed before it touched the server, which goes on as it was.
 * It stays for a day, or until the next rebuild or other deployment.
 */
const RebuildFailureNotice = ({ server }: { server: Server | undefined }) => {
    const { t } = useLingui()
    // Read again on every mount: this mounts as the progress screen goes, and
    // a copy from before the rebuild would say nothing about it.
    const { data: deployment } = useServerDeployment(undefined, {
        refetchOnMount: 'always',
    })

    const hasFailed = hasRebuildJustFailed(deployment)
    const { data: groups } = useImageGroups(
        hasFailed && server?.permissions.includes('settings.reinstall')
            ? server.uuid
            : undefined
    )

    if (!deployment || !hasFailed) return null

    const step = deployment.steps.find(
        step => step.status === DeploymentStatus.Failed
    )
    const family = groups?.find(group =>
        group.definitions?.some(({ uuid }) => uuid === deployment.image?.uuid)
    )?.name
    const image =
        deployment.image && isolate(imageLabel(family, deployment.image.name))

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

import { Deployment, DeploymentStatus } from '@/features/servers/types'
import { isolate } from '@/utils/bidi.ts'
import { t } from '@lingui/core/macro'

import { toast } from '@/components/ui/Toast'

/** The screen goes away with the restore, so a message says how it ended. */
const announceRestore = (serverName: string, deployment: Deployment) => {
    const server = isolate(serverName)
    const backup = isolate(deployment.backupName ?? '')
    const didNotStart = deployment.steps.some(
        step =>
            step.name === 'start-vm' && step.status === DeploymentStatus.Failed
    )

    toast.add({
        title: backup ? t`Restored from ${backup}` : t`Backup restored`,
        description: didNotStart
            ? t`${server} didn't start again. Try starting it yourself.`
            : deployment.shouldStartOnCompletion
              ? t`${server} is running again.`
              : t`${server} is still off, as it was before.`,
        type: didNotStart ? 'warning' : 'success',
    })
}

export default announceRestore

import type { Node } from '@/types/node.ts'
import { Trans } from '@lingui/react/macro'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

/**
 * This node's side of its cluster can't outvote the rest, so Proxmox locks the
 * configuration of everything on it. Convoy refuses Start, Restart and Rebuild
 * meanwhile, because a server that is shut down couldn't come back.
 */
const QuorumNotice = ({ node }: { node: Node }) => {
    if (node.hasQuorum !== false) return null

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>
                <Trans>The cluster has no quorum</Trans>
            </AlertTitle>
            <AlertDescription>
                <Trans>
                    Running servers keep running, but Proxmox can't start or
                    change any. Bring the cluster's other nodes back online, or
                    check the network between them.
                </Trans>
            </AlertDescription>
        </Alert>
    )
}

export default QuorumNotice

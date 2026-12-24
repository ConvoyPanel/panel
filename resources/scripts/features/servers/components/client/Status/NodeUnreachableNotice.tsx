import { Trans } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'

interface Props {
    /** For an administrator, the node to open. */
    nodeId?: number
}

/**
 * Above every page of a server whose node doesn't answer. The specifications,
 * addresses, backups and activity are the panel's own records and still show;
 * the rest of the page has nothing to read.
 */
const NodeUnreachableNotice = ({ nodeId }: Props) => (
    <Alert variant={'warning'}>
        <AlertTitle>
            <Trans>This server's node can't be reached</Trans>
        </AlertTitle>
        <AlertDescription>
            <Trans>
                Convoy can't tell whether the server is running. Power actions,
                the console, usage and firewall changes don't work until the
                node is back.
            </Trans>
        </AlertDescription>
        {nodeId !== undefined && (
            <AlertAction>
                <Button variant={'outline'} size={'sm'} asChild>
                    <Link
                        to={'/admin/nodes/$nodeId'}
                        params={{ nodeId: String(nodeId) }}
                    >
                        <Trans>Open node</Trans>
                    </Link>
                </Button>
            </AlertAction>
        )}
    </Alert>
)

export default NodeUnreachableNotice

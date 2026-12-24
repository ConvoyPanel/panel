import { Trans } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

import { Button } from '@/components/ui/Button'
import { NoticeLine } from '@/components/ui/Notice'

interface Props {
    /** For an administrator, the node to open. */
    nodeId?: number
}

/**
 * On every page of a server whose node doesn't answer. The specifications,
 * addresses, backups and activity are the panel's own records and still show;
 * the rest of the page has nothing to read.
 */
const NodeUnreachableNotice = ({ nodeId }: Props) => (
    <NoticeLine
        action={
            nodeId !== undefined && (
                <Button variant={'outline'} size={'sm'} asChild>
                    <Link
                        to={'/admin/nodes/$nodeId'}
                        params={{ nodeId: String(nodeId) }}
                    >
                        <Trans>Open node</Trans>
                    </Link>
                </Button>
            )
        }
    >
        <Trans>
            This server's node can't be reached. Power, the console, usage and
            the firewall don't work until it's back.
        </Trans>
    </NoticeLine>
)

export default NodeUnreachableNotice

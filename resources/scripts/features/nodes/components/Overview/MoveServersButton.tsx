import type { Node } from '@/types/node.ts'
import { Trans } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

import { Button } from '@/components/ui/Button'

/** Where emptying a node starts. A node without servers has nothing to move. */
const MoveServersButton = ({ node }: { node: Node }) =>
    node.serversCount > 0 && (
        <Button asChild variant={'outline'}>
            <Link
                to={'/admin/nodes/$nodeId/servers'}
                params={{ nodeId: String(node.id) }}
            >
                <Trans>Move servers</Trans>
            </Link>
        </Button>
    )

export default MoveServersButton

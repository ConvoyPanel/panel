import MigrateServersDialog from '@/features/servers/components/admin/migration/MigrateServersDialog.tsx'
import type { Node } from '@/types/node.ts'
import { Trans } from '@lingui/react/macro'

import { Button } from '@/components/ui/Button'

/** Where emptying a node starts. A node without servers has nothing to move. */
const MoveServersButton = ({ node }: { node: Node }) =>
    node.serversCount > 0 && (
        <MigrateServersDialog
            nodeId={node.id}
            trigger={
                <Button variant={'outline'}>
                    <Trans>Move servers</Trans>
                </Button>
            }
        />
    )

export default MoveServersButton

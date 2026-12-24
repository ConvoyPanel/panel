import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import { useSetAcceptingServers } from '@/features/nodes/api.ts'
import MoveServersButton from '@/features/nodes/components/Overview/MoveServersButton.tsx'
import type { Node } from '@/types/node.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

/** What an admin opens a full or failing node's page for. Delete is in its settings. */
const NodeActions = ({ node }: { node: Node }) => {
    const { t } = useLingui()
    const setAccepting = useSetAcceptingServers(node.id)
    const canManageNodes = useAdminPermission('nodes.manage')
    const canManageServers = useAdminPermission('servers.manage')

    return (
        <>
            {canManageServers && <MoveServersButton node={node} />}
            {canManageNodes && (
                <Button
                    variant={'outline'}
                    loading={setAccepting.isPending}
                    onClick={() =>
                        setAccepting.mutate(!node.isAcceptingServers, {
                            onError: error =>
                                toast.add({
                                    title: t`Couldn’t save the node.`,
                                    description: getApiErrorReason(error),
                                    type: 'error',
                                }),
                        })
                    }
                >
                    {node.isAcceptingServers ? (
                        <Trans>Stop new servers</Trans>
                    ) : (
                        <Trans>Take new servers</Trans>
                    )}
                </Button>
            )}
        </>
    )
}

export default NodeActions

import { deleteNode, nodeQueries } from '@/features/nodes/api.ts'
import type { Node } from '@/types/node.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { useMutation } from '@tanstack/react-query'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { toast } from '@/components/ui/Toast'

interface Options {
    /** Runs after a successful delete. The overview leaves for the list. */
    onDeleted?: () => void
}

/**
 * Deleting a node, shared by the node list and the node's overview. A node
 * with servers on it is refused in the dialog, with the count, the same way
 * user deletion refuses an account that owns servers.
 */
const useNodeDeletion = ({ onDeleted }: Options = {}) => {
    const confirm = useConfirmationStore(state => state.confirm)

    const { mutate: remove } = useMutation({
        mutationFn: (node: Node) => deleteNode(node.id),
        onSuccess: async () => {
            toast.add({ title: 'Node deleted', type: 'success' })
            await queryClient.invalidateQueries({
                queryKey: nodeQueries.all(),
            })
            onDeleted?.()
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, "Couldn't delete the node"),
                type: 'error',
            }),
    })

    const confirmAndDelete = async (node: Node) => {
        const blocked = node.serversCount > 0
        const servers = `${node.serversCount} server${node.serversCount === 1 ? '' : 's'}`

        const confirmed = await confirm({
            title: blocked
                ? `${isolate(node.displayName)} still has servers`
                : `Delete ${isolate(node.displayName)}?`,
            description: blocked
                ? `${servers} ${node.serversCount === 1 ? 'is' : 'are'} still on this node. Migrate or delete ${node.serversCount === 1 ? 'it' : 'them'} first.`
                : "Deleting this node removes it and its storages, network interfaces and ISOs from Convoy. Nothing on the Proxmox host is changed. This can't be undone.",
            confirmText: 'Delete',
            cancelText: blocked ? 'Close' : 'Cancel',
            confirmButton: { variant: 'destructive', disabled: blocked },
            placement: blocked ? 'center' : 'auto',
        })

        if (confirmed) remove(node)
    }

    return { confirmAndDelete }
}

export default useNodeDeletion

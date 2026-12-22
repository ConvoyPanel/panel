import { deleteNode, nodeQueries } from '@/features/nodes/api.ts'
import ForceDeleteNodeDialog from '@/features/nodes/components/Delete/ForceDeleteNodeDialog.tsx'
import type { Node } from '@/types/node.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage, isConflictError } from '@/utils/http.ts'
import { useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import type { AxiosError } from 'axios'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { toast } from '@/components/ui/Toast'

interface Options {
    /** Runs after a successful delete. The overview leaves for the list. */
    onDeleted?: () => void
}

/**
 * Deleting a node, shared by the node list and the node's overview. A node
 * with no servers is a plain confirmation. One with servers opens a dialog
 * that says to migrate or delete them first, and offers to delete the node
 * with them anyway, for a node that is gone.
 *
 * Returns the dialog to render once on the page, because a menu item that
 * opens it unmounts with its menu.
 */
const useNodeDeletion = ({ onDeleted }: Options = {}) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(state => state.confirm)
    const [blocked, setBlocked] = useState<Node | null>(null)

    const { mutate: remove, isPending } = useMutation({
        mutationFn: ({ node, force }: { node: Node; force: boolean }) =>
            deleteNode(node.id, { force }),
        onSuccess: async () => {
            setBlocked(null)
            toast.add({ title: t`Node deleted`, type: 'success' })
            await queryClient.invalidateQueries({
                queryKey: nodeQueries.all(),
            })
            onDeleted?.()
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't delete the node`),
                // A migration to or from the node, which the page doesn't show.
                description: isConflictError(e)
                    ? (e as AxiosError<{ message: string }>).response?.data
                          .message
                    : undefined,
                type: 'error',
            }),
    })

    const confirmAndDelete = async (node: Node) => {
        if (node.serversCount > 0) {
            setBlocked(node)

            return
        }

        const name = isolate(node.displayName)
        const confirmed = await confirm({
            title: t`Delete ${name}?`,
            description: t`Deleting this node removes it and its storages, network interfaces and ISOs from Convoy. Nothing on the Proxmox host is changed. This can't be undone.`,
            confirmText: t`Delete`,
            cancelText: t`Cancel`,
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) remove({ node, force: false })
    }

    const dialog = (
        <ForceDeleteNodeDialog
            node={blocked}
            isPending={isPending}
            onOpenChange={() => setBlocked(null)}
            onConfirm={() => blocked && remove({ node: blocked, force: true })}
        />
    )

    return { confirmAndDelete, dialog }
}

export default useNodeDeletion

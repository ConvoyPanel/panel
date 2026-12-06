import { detachNode } from '@/features/ipam/api.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { Route } from '@/routes/_app/admin/_dashboard/ipam/$addressBlockGroupId.tsx'
import { PaginatedNetworkInterfaces } from '@/types/network-interface.ts'
import { Node } from '@/types/node.ts'
import { Mutator } from '@/types/query.ts'

import { Button } from '@/components/ui/Button'
import {
    ResponsiveDialog,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

interface Props {
    mutate: Mutator<PaginatedNetworkInterfaces>
    node: Node | null
    open: boolean
    onOpenChange: (open: boolean) => void
}

const DetachNodeModal = ({ mutate, node, open, onOpenChange }: Props) => {
    const { addressBlockGroupId } = Route.useParams()

    const [state, submit] = useAsyncFunction(async () => {
        try {
            if (!node) return

            await detachNode(Number(addressBlockGroupId), node.id)
            await mutate(data => {
                if (!data) return

                return {
                    ...data,
                    items: data.items.filter(item => item.nodeId !== node.id),
                }
            }, false)
            toast.add({ title: 'Node detached', type: 'success' })
            onOpenChange(false)
        } catch (e) {
            toast.add({ title: "Couldn't detach the node", type: 'error' })
            throw e
        }
    })

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        Detach {node?.displayName || 'node'}?
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        Detaching this node stops its servers from getting new
                        addresses from this block group. Addresses already
                        assigned stay assigned.
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose
                        render={<Button variant='ghost'>Cancel</Button>}
                    />
                    <Button
                        autoFocus
                        loading={state.loading}
                        variant='destructive'
                        onClick={submit}
                    >
                        Detach
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DetachNodeModal

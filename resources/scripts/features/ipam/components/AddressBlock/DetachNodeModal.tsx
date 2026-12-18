import { detachNode } from '@/features/ipam/api.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { Route } from '@/routes/_app/admin/_dashboard/ipam/$addressBlockGroupId.tsx'
import {
    NetworkInterface,
    PaginatedNetworkInterfaces,
} from '@/types/network-interface.ts'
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
    networkInterface: NetworkInterface | null
    open: boolean
    onOpenChange: (open: boolean) => void
}

/** Detaches the pool from one bridge, the row it was opened from. */
const DetachNodeModal = ({
    mutate,
    networkInterface,
    open,
    onOpenChange,
}: Props) => {
    const { addressBlockGroupId } = Route.useParams()

    const [state, submit] = useAsyncFunction(async () => {
        try {
            if (!networkInterface) return

            await detachNode(
                Number(addressBlockGroupId),
                networkInterface.nodeId,
                networkInterface.id
            )
            await mutate(data => {
                if (!data) return

                return {
                    ...data,
                    items: data.items.filter(
                        item => item.id !== networkInterface.id
                    ),
                }
            }, false)
            toast.add({ title: 'Bridge detached', type: 'success' })
            onOpenChange(false)
        } catch (e) {
            toast.add({ title: "Couldn't detach the bridge", type: 'error' })
            throw e
        }
    })

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        Detach {networkInterface?.name ?? 'bridge'}
                        {networkInterface?.node && (
                            <>
                                {' '}
                                on{' '}
                                <bdi>{networkInterface.node.displayName}</bdi>
                            </>
                        )}
                        ?
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        Servers on this bridge stop getting new addresses from
                        this pool. Addresses already assigned stay assigned. The
                        node's other bridges keep the pool.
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

import useNetworkInterfacesModalStore from '@/features/nodes/hooks/use-network-interfaces-modal-store.ts'
import {
    deleteNetworkInterface,
    networkInterfaceQueries,
} from '@/features/nodes/network-interfaces/api.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Route } from '@/routes/_app/admin/nodes.$nodeId/network.tsx'
import { NetworkInterface } from '@/types/network-interface.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { AxiosError } from 'axios'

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

const DeleteNetworkInterfaceModal = () => {
    const { t } = useLingui()
    const { nodeId } = Route.useParams()
    const mutate = useQueryMutator<NetworkInterface[]>(
        networkInterfaceQueries.all(Number(nodeId))
    )
    const {
        open,
        data: networkInterface,
        close,
    } = useModal(useNetworkInterfacesModalStore, 'delete')

    const name = networkInterface?.name

    const [state, submit] = useAsyncFunction(
        async (currentNetworkInterface: NetworkInterface) => {
            try {
                await deleteNetworkInterface(
                    Number(nodeId),
                    currentNetworkInterface.id
                )

                await mutate(data => {
                    if (!data) return data
                    return data.filter(
                        item => item.id !== currentNetworkInterface.id
                    )
                }, false)

                toast.add({
                    title: t`Network interface deleted`,
                    type: 'success',
                })
                close()
            } catch (e) {
                let message = t`Couldn’t delete the network interface.`

                if (e instanceof AxiosError && e.response?.data.message) {
                    message = e.response.data.message
                }

                toast.add({ title: message, type: 'error' })

                throw e
            }
        }
    )

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>
                            Delete <bdi>{name}</bdi>?
                        </Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        {networkInterface?.isManagedNat
                            ? t`This also removes its SDN zone from Proxmox and deletes its address pool.`
                            : t`Deleting this network interface only removes it from Convoy. The bridge stays on the node.`}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose
                        render={
                            <Button variant={'ghost'}>
                                <Trans>Cancel</Trans>
                            </Button>
                        }
                    />
                    <Button
                        autoFocus
                        loading={state.loading}
                        variant={'destructive'}
                        onClick={() =>
                            networkInterface && submit(networkInterface)
                        }
                    >
                        <Trans>Delete network interface</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DeleteNetworkInterfaceModal

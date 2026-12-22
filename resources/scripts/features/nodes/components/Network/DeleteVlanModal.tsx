import useVlansModalStore from '@/features/nodes/hooks/use-vlans-modal-store.ts'
import {
    deleteVlan,
    networkInterfaceQueries,
    removeVlan,
    withVlans,
} from '@/features/nodes/network-interfaces/api.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Route } from '@/routes/_app/admin/nodes.$nodeId/network.tsx'
import { NetworkInterface, Vlan } from '@/types/network-interface.ts'
import { plural } from '@lingui/core/macro'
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

const DeleteVlanModal = () => {
    const { t } = useLingui()
    const { nodeId } = Route.useParams()
    const mutate = useQueryMutator<NetworkInterface[]>(
        networkInterfaceQueries.all(Number(nodeId))
    )
    const { open, data, close } = useModal(useVlansModalStore, 'delete')

    const networkInterface = data?.networkInterface
    const vlan = data?.vlan ?? null

    const [state, submit] = useAsyncFunction(
        async (interfaceId: number, target: Vlan) => {
            if (target.id == null) return

            try {
                await deleteVlan(Number(nodeId), interfaceId, target.id)

                await mutate(withVlans(interfaceId, removeVlan(target)), false)

                toast.add({ title: t`VLAN deleted`, type: 'success' })
                close()
            } catch (e) {
                let message = t`Couldn’t delete the VLAN.`

                if (e instanceof AxiosError && e.response?.data.message) {
                    message = e.response.data.message
                }

                toast.add({ title: message, type: 'error' })

                throw e
            }
        }
    )

    const servers = vlan?.serversCount ?? 0
    const inUse = servers > 0
    const tag = vlan?.tag

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Delete VLAN {tag}?</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        {inUse
                            ? /* Deliberately not framed as a warning about
                                 losing connectivity: the tag lives on the
                                 servers, so nothing about their networking
                                 changes. Only the name goes away. */
                              plural(servers, {
                                  one: `Deleting this VLAN only removes its name. Its server keeps tag ${tag}, and the VLAN stays listed as undeclared.`,
                                  other: `Deleting this VLAN only removes its name. Its # servers keep tag ${tag}, and the VLAN stays listed as undeclared.`,
                              })
                            : t`Deleting this VLAN removes it from Convoy. No servers use it.`}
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
                            networkInterface &&
                            vlan &&
                            submit(networkInterface.id, vlan)
                        }
                    >
                        <Trans>Delete VLAN</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DeleteVlanModal

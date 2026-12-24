import NetworkInterfaceFields from '@/features/nodes/components/Network/NetworkInterfaceFields.tsx'
import useNetworkInterfacesModalStore from '@/features/nodes/hooks/use-network-interfaces-modal-store.ts'
import {
    forwardingValues,
    networkInterfaceQueries,
    networkInterfaceSchema,
    updateNetworkInterface,
    useNodeBridges,
} from '@/features/nodes/network-interfaces/api.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Route as NetworkRoute } from '@/routes/_app/admin/nodes.$nodeId/network.tsx'
import { NetworkInterface } from '@/types/network-interface.ts'
import { setFormError } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const EditNetworkInterfaceModal = () => {
    const { t } = useLingui()
    const { nodeId } = NetworkRoute.useParams()
    const mutate = useQueryMutator<NetworkInterface[]>(
        networkInterfaceQueries.all(Number(nodeId))
    )
    const {
        open,
        data: networkInterface,
        close,
    } = useModal(useNetworkInterfacesModalStore, 'edit')
    const { data: bridges } = useNodeBridges(Number(nodeId), open)

    // Proxmox sets the VLAN mode of a bridge it lists, and a NAT network's
    // vnet is never VLAN-aware.
    const isFromNode =
        (networkInterface?.isManagedNat ?? false) ||
        (bridges?.some(bridge => bridge.name === networkInterface?.name) ??
            false)

    const form = useForm({
        resolver: zodResolver(networkInterfaceSchema),
        defaultValues: {
            name: '',
            description: '',
            isVlanAware: false,
            vlanTag: '' as number | string | null,
            isPlacementTarget: true,
            serversReachEachOther: undefined as boolean | undefined,
            ...forwardingValues(),
        },
    })
    const isVlanAware = form.watch('isVlanAware')

    useEffect(() => {
        if (!networkInterface) return

        form.reset({
            name: networkInterface.name,
            description: networkInterface.description ?? '',
            isVlanAware: networkInterface.isVlanAware,
            vlanTag: networkInterface.vlanTag ?? '',
            isPlacementTarget: networkInterface.isPlacementTarget,
            serversReachEachOther: networkInterface.isManagedNat
                ? !networkInterface.isIsolated
                : undefined,
            ...forwardingValues(networkInterface),
        })
    }, [networkInterface])

    useEffect(() => {
        if (!isVlanAware) {
            form.setValue('vlanTag', '')
        }
    }, [form, isVlanAware])

    const submit = async (data: z.infer<typeof networkInterfaceSchema>) => {
        if (!networkInterface) return

        try {
            const updatedInterface = await updateNetworkInterface(
                Number(nodeId),
                networkInterface.id,
                isFromNode ? { ...data, isVlanAware: undefined } : data
            )

            await mutate(data => {
                if (!data) return

                return data.map(item => {
                    if (item.id === updatedInterface.id) {
                        return updatedInterface
                    }
                    return item
                })
            }, false)

            close()
            toast.add({ title: t`Network interface saved`, type: 'success' })
        } catch (e) {
            setFormError(form, e, t`Couldn’t save the network interface.`, {
                is_isolated: 'serversReachEachOther',
            })
        }
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Edit network interface</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form
                        noValidate
                        onSubmit={form.handleSubmit(submit as any)}
                    >
                        <ResponsiveDialogBody>
                            <NetworkInterfaceFields
                                fromNode={isFromNode}
                                allowedVlanTags={
                                    networkInterface?.allowedVlanTags
                                }
                                placement
                                managedNat={networkInterface?.isManagedNat}
                            />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                <Trans>Save changes</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default EditNetworkInterfaceModal

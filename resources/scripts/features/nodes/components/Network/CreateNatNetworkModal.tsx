import { PortForwardingFields } from '@/features/nodes/components/Network/NetworkInterfaceFields.tsx'
import {
    createNatNetwork,
    forwardingValues,
    natNetworkSchema,
    networkInterfaceQueries,
} from '@/features/nodes/network-interfaces/api.ts'
import useAfterClose from '@/hooks/use-after-close.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Route as NetworkRoute } from '@/routes/_app/admin/nodes.$nodeId/network.tsx'
import { NetworkInterface } from '@/types/network-interface.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans } from '@lingui/react/macro'
import { useQueryClient } from '@tanstack/react-query'
import { AxiosError } from 'axios'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm, TextareaForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const emptyValues = {
    name: '',
    cidr: '',
    description: '',
    ...forwardingValues(),
}

/**
 * A private network on this node, created in Proxmox as an SDN Simple zone
 * with SNAT, plus an address pool for it.
 */
const CreateNatNetworkModal = () => {
    const { nodeId } = NetworkRoute.useParams()
    const id = Number(nodeId)
    const queryClient = useQueryClient()
    const mutate = useQueryMutator<NetworkInterface[]>(
        networkInterfaceQueries.all(id)
    )
    const [open, setOpen] = useState(false)

    const form = useForm({
        resolver: zodResolver(natNetworkSchema),
        defaultValues: emptyValues,
    })

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const changeOpen = (next: boolean) => {
        if (!next) {
            afterClose(() => form.reset(emptyValues))
        }

        setOpen(next)
    }

    const submit = async (data: z.infer<typeof natNetworkSchema>) => {
        try {
            const created = await createNatNetwork(id, data)

            await mutate(existing => existing?.concat(created), false)
            // The node now reports the vnet as a bridge.
            await queryClient.invalidateQueries({
                queryKey: networkInterfaceQueries.bridges(id).queryKey,
            })

            changeOpen(false)
            toast.add({ title: 'NAT network created', type: 'success' })
        } catch (e) {
            if (handleFormErrors(e, form.setError)) return

            const message =
                e instanceof AxiosError && e.response?.status === 502
                    ? e.response.data.message
                    : null

            toast.add({
                title: 'Couldn’t create the NAT network.',
                description: message ?? undefined,
                type: 'error',
            })
        }
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={changeOpen}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <ResponsiveDialogTrigger
                render={<Button variant={'outline'}>Create NAT network</Button>}
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        Create NAT network
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Creates a Proxmox SDN zone on this node. Servers on
                            it reach the internet through the node’s address.
                            It’s IPv4 only. For IPv6, use a bridge with an IPv6
                            pool.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit as any)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <InputForm
                                    name={'name'}
                                    label={'Name'}
                                    placeholder={'natnet'}
                                    autoComplete={'off'}
                                    description={
                                        'Up to 8 lowercase letters and digits. Proxmox uses it for the zone and the bridge.'
                                    }
                                />
                                <InputForm
                                    name={'cidr'}
                                    label={'Network'}
                                    placeholder={'10.10.0.0/24'}
                                    autoComplete={'off'}
                                    description={
                                        'The first address is the gateway.'
                                    }
                                />
                                <TextareaForm
                                    name={'description'}
                                    label={'Description'}
                                />
                                <PortForwardingFields />
                            </FieldGroup>
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        Cancel
                                    </Button>
                                }
                            />
                            <FormButton>Create NAT network</FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default CreateNatNetworkModal

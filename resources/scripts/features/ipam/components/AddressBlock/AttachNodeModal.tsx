import { attachNode } from '@/features/ipam/api.ts'
import PoolVlanPicker from '@/features/ipam/components/AddressBlock/PoolVlanPicker.tsx'
import { useNetworkInterfaces } from '@/features/nodes/network-interfaces/api.ts'
import NetworkInterfacePicker from '@/features/servers/components/admin/Create/pickers/NetworkInterfacePicker.tsx'
import NodePicker from '@/features/servers/components/admin/Create/pickers/NodePicker.tsx'
import useAfterClose from '@/hooks/use-after-close.ts'
import { Route } from '@/routes/_app/admin/_dashboard/ipam/$addressBlockGroupId.tsx'
import { PaginatedNetworkInterfaces } from '@/types/network-interface.ts'
import { Mutator } from '@/types/query.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const schema = z.object({
    nodeId: z.string().min(1, { error: () => t`Required` }),
    networkInterfaceId: z.string().min(1, { error: () => t`Required` }),
    // '' is any VLAN.
    vlanTag: z.string(),
})

interface Props {
    mutate: Mutator<PaginatedNetworkInterfaces>
}

const AttachNodeModal = ({ mutate }: Props) => {
    const { addressBlockGroupId } = Route.useParams()
    const [open, setOpen] = useState(false)

    const form = useForm({
        resolver: zodResolver(schema),
        defaultValues: {
            nodeId: '',
            networkInterfaceId: '',
            vlanTag: '',
        },
    })

    const nodeId = form.watch('nodeId')
    const networkInterfaceId = form.watch('networkInterfaceId')
    const { data: interfaces } = useNetworkInterfaces(
        nodeId ? Number(nodeId) : null
    )
    const bridge = interfaces?.find(
        item => String(item.id) === networkInterfaceId
    )

    // A VLAN only means something on the bridge it was picked for.
    useEffect(() => {
        form.setValue('vlanTag', '')
    }, [form, networkInterfaceId])

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const submit = async (data: z.infer<typeof schema>) => {
        try {
            await attachNode(
                Number(addressBlockGroupId),
                Number(data.networkInterfaceId),
                bridge?.isVlanAware && data.vlanTag
                    ? Number(data.vlanTag)
                    : null
            )
            await mutate()
            afterClose(() => form.reset())
            setOpen(false)
            toast.add({ title: t`Node attached`, type: 'success' })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({ title: t`Couldn't attach the node`, type: 'error' })
            }
        }
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={setOpen}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <ResponsiveDialogTrigger
                render={
                    <Button>
                        <IconPlus className='size-4' />{' '}
                        <Trans>Attach node</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Attach node</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <NodePicker />
                                <NetworkInterfacePicker
                                    nodeId={nodeId ? Number(nodeId) : null}
                                />
                                {bridge?.isVlanAware && (
                                    <PoolVlanPicker networkInterface={bridge} />
                                )}
                            </FieldGroup>
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className='mt-4'>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant='ghost' type='button'>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                <Trans>Attach node</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default AttachNodeModal

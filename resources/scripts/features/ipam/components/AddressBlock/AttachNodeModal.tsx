import { attachNode } from '@/features/ipam/api.ts'
import PoolNodeFields, {
    PoolVlanDialog,
} from '@/features/ipam/components/AddressBlock/PoolNodeFields.tsx'
import { poolNodeFields } from '@/features/ipam/network.ts'
import useAfterClose from '@/hooks/use-after-close.ts'
import { Route } from '@/routes/_app/admin/_dashboard/ipam/$addressBlockGroupId.tsx'
import { PaginatedNetworkInterfaces } from '@/types/network-interface.ts'
import { Mutator } from '@/types/query.ts'
import { setFormError } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useState } from 'react'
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

const schema = z.object(poolNodeFields)

interface Props {
    mutate: Mutator<PaginatedNetworkInterfaces>
}

const AttachNodeModal = ({ mutate }: Props) => {
    const { t } = useLingui()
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

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const submit = async (data: z.infer<typeof schema>) => {
        try {
            await attachNode(
                Number(addressBlockGroupId),
                Number(data.networkInterfaceId),
                data.vlanTag ? Number(data.vlanTag) : null
            )
            await mutate()
            afterClose(() => form.reset())
            setOpen(false)
            toast.add({ title: t`Node attached`, type: 'success' })
        } catch (e) {
            setFormError(form, e, t`Couldn't attach the node`)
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
                    <form noValidate onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <PoolNodeFields />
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
                    <PoolVlanDialog />
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default AttachNodeModal

import { createAddressBlockGroup, newPoolSchema } from '@/features/ipam/api.ts'
import NetworkFields from '@/features/ipam/components/AddressBlock/NetworkFields.tsx'
import PoolNodeFields, {
    PoolVlanDialog,
} from '@/features/ipam/components/AddressBlock/PoolNodeFields.tsx'
import { ONE_ADDRESS } from '@/features/ipam/network.ts'
import { useNodeOptions } from '@/features/servers/components/admin/Create/pickers/NodePicker.tsx'
import useAfterClose from '@/hooks/use-after-close.ts'
import { PaginatedAddressBlockGroups } from '@/types/address-block-group.ts'
import { Mutator } from '@/types/query.ts'
import { setFormError } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useNavigate } from '@tanstack/react-router'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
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

interface Props {
    mutate: Mutator<PaginatedAddressBlockGroups>
}

/**
 * The pool, its first network and the bridge that uses it. More blocks and
 * nodes, nameservers and a description are added on the pool's own page.
 */
const CreateBlockGroupModal = ({ mutate }: Props) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)
    const navigate = useNavigate()
    // Without a node there is nothing to attach the pool to yet.
    const { data: nodes } = useNodeOptions()
    const hasNodes = nodes === undefined || nodes.items.length > 0
    const schema = newPoolSchema(hasNodes)

    const form = useForm({
        resolver: zodResolver(schema),
        defaultValues: {
            name: '',
            network: '',
            gateway: '',
            eachServerGets: ONE_ADDRESS,
            nodeId: '',
            networkInterfaceId: '',
            vlanTag: '',
        },
    })

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const submit = async (data: z.infer<typeof schema>) => {
        try {
            const blockGroup = await createAddressBlockGroup(data)

            await mutate(data => {
                if (!data) return

                return {
                    ...data,
                    items: [blockGroup, ...data.items],
                }
            }, false)

            afterClose(() => form.reset())
            setOpen(false)
            toast.add({ title: t`Pool added`, type: 'success' })
            await navigate({
                to: '/admin/ipam/$addressBlockGroupId',
                params: { addressBlockGroupId: String(blockGroup.id) },
            })
        } catch (e) {
            setFormError(form, e, t`Couldn't add the pool`, {
                cidr: 'network',
                prefix_length_to: 'eachServerGets',
            })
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
                        <IconPlus className={'size-4'} />{' '}
                        <Trans>Add pool</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Add pool</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form noValidate onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <InputForm name={'name'} label={t`Name`} />
                                <NetworkFields />
                                {hasNodes && <PoolNodeFields />}
                            </FieldGroup>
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
                                <Trans>Add pool</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                    <PoolVlanDialog />
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default CreateBlockGroupModal

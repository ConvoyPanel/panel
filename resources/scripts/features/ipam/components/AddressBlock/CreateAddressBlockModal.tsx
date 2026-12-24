import {
    blockFormFields,
    blockFormSchema,
    createAddressBlock,
} from '@/features/ipam/blocks/api.ts'
import NetworkFields from '@/features/ipam/components/AddressBlock/NetworkFields.tsx'
import { ONE_ADDRESS, toBlockRange } from '@/features/ipam/network.ts'
import useAfterClose from '@/hooks/use-after-close.ts'
import { PaginatedAddressBlocks } from '@/types/address-block.ts'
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
import { InputForm, TextareaForm } from '@/components/ui/Forms'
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
    addressBlockGroupId: number
    mutate: Mutator<PaginatedAddressBlocks>
}

const CreateAddressBlockModal = ({ addressBlockGroupId, mutate }: Props) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)

    const form = useForm({
        resolver: zodResolver(blockFormSchema),
        defaultValues: {
            name: '',
            description: '',
            network: '',
            gateway: '',
            eachServerGets: ONE_ADDRESS,
            macAddress: '',
        },
    })

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const submit = async (data: z.infer<typeof blockFormSchema>) => {
        try {
            const addressBlock = await createAddressBlock(addressBlockGroupId, {
                ...data,
                ...toBlockRange(data),
            })

            await mutate(data => {
                if (!data) return

                return {
                    ...data,
                    items: [addressBlock, ...data.items],
                }
            }, false)

            afterClose(() => form.reset())
            setOpen(false)
            toast.add({ title: t`Block added`, type: 'success' })
        } catch (e) {
            setFormError(form, e, t`Couldn't add the block`, blockFormFields)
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
                        <Trans>Add block</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Add block</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form noValidate onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <InputForm name={'name'} label={t`Name`} />
                                <TextareaForm
                                    name={'description'}
                                    label={t`Description`}
                                />
                                <NetworkFields />
                                <InputForm
                                    name={'macAddress'}
                                    technical
                                    label={t`MAC address`}
                                />
                            </FieldGroup>
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'sm:mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                <Trans>Add block</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default CreateAddressBlockModal

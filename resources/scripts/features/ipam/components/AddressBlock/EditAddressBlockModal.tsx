import { useAddressBlockGroup } from '@/features/ipam/api.ts'
import {
    addressBlockSchema,
    updateAddressBlock,
} from '@/features/ipam/blocks/api.ts'
import { useAddressBlockModal } from '@/features/ipam/hooks/use-address-block-modal.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import { PaginatedAddressBlocks } from '@/types/address-block.ts'
import { Mutator } from '@/types/query.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { FieldDescription, FieldGroup } from '@/components/ui/Field'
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
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

interface Props {
    addressBlockGroupId: number
    mutate: Mutator<PaginatedAddressBlocks>
}

const EditAddressBlockModal = ({ addressBlockGroupId, mutate }: Props) => {
    const {
        open,
        data: addressBlock,
        close,
    } = useModal(useAddressBlockModal, 'edit')
    const { data: group } = useAddressBlockGroup()
    const natNetwork = group?.natNetwork ?? null

    const form = useForm({
        resolver: zodResolver(addressBlockSchema),
        defaultValues: {
            name: '',
            description: '',
            version: addressBlock?.version,
            baseIp: '',
            gateway: '',
            macAddress: '',
            prefixLengthFrom: 0,
            prefixLengthTo: 0,
        },
    })

    useEffect(() => {
        if (!addressBlock) return

        form.reset({
            name: addressBlock.name || '',
            description: addressBlock.description || '',
            version: addressBlock.version,
            baseIp: addressBlock.baseIp,
            gateway: addressBlock.gateway || '',
            macAddress: addressBlock.macAddress || '',
            prefixLengthFrom: addressBlock.prefixLengthFrom,
            prefixLengthTo: addressBlock.prefixLengthTo,
        })
    }, [addressBlock])

    const submit = async (data: z.infer<typeof addressBlockSchema>) => {
        try {
            if (!addressBlock) return

            const updatedAddressBlock = await updateAddressBlock(
                addressBlockGroupId,
                addressBlock.id,
                data
            )

            await mutate(data => {
                if (!data) return

                return {
                    ...data,
                    items: data.items.map(item => {
                        if (item.id === updatedAddressBlock.id) {
                            return updatedAddressBlock
                        }
                        return item
                    }),
                }
            }, false)

            close()
            toast.add({ title: 'Block updated', type: 'success' })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({ title: "Couldn't save changes", type: 'error' })
            }
        }
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>Edit block</ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit as any)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <InputForm name={'name'} label={'Name'} />
                                <TextareaForm
                                    name={'description'}
                                    label={'Description'}
                                />
                                <div className={'grid gap-4 sm:grid-cols-2'}>
                                    <InputForm
                                        name={'baseIp'}
                                        label={'Base IP'}
                                        disabled={!!natNetwork}
                                    />
                                    <InputForm
                                        name={'gateway'}
                                        label={'Gateway'}
                                        disabled={!!natNetwork}
                                    />
                                </div>
                                <div className={'grid grid-cols-2 gap-4'}>
                                    <InputForm
                                        name={'prefixLengthFrom'}
                                        label={'Source prefix length'}
                                        type={'number'}
                                        min={0}
                                        max={128}
                                        disabled={!!natNetwork}
                                    />
                                    <InputForm
                                        name={'prefixLengthTo'}
                                        label={'Output prefix length'}
                                        type={'number'}
                                        min={0}
                                        max={128}
                                        disabled={!!natNetwork}
                                    />
                                </div>
                                {natNetwork && (
                                    <FieldDescription className={'-mt-2'}>
                                        The range and gateway are{' '}
                                        {natNetwork.name}’s subnet in Proxmox,
                                        so they can’t change.
                                    </FieldDescription>
                                )}
                                <InputForm
                                    name={'macAddress'}
                                    label={'MAC address'}
                                />
                            </FieldGroup>
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'sm:mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        Cancel
                                    </Button>
                                }
                            />
                            <FormButton>Save</FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default EditAddressBlockModal

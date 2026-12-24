import { useAddressBlockGroup } from '@/features/ipam/api.ts'
import {
    addressBlockSchema,
    updateAddressBlock,
} from '@/features/ipam/blocks/api.ts'
import GatewayNote from '@/features/ipam/components/AddressBlock/GatewayNote.tsx'
import { useAddressBlockModal } from '@/features/ipam/hooks/use-address-block-modal.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import { PaginatedAddressBlocks } from '@/types/address-block.ts'
import { Mutator } from '@/types/query.ts'
import { setFormError } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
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
    const { t } = useLingui()
    const confirm = useConfirmationStore(state => state.confirm)
    const {
        open,
        data: addressBlock,
        close,
    } = useModal(useAddressBlockModal, 'edit')
    const { data: group } = useAddressBlockGroup()
    const natNetwork = group?.natNetwork ?? null
    const natName = natNetwork?.name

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

            const held = addressBlock.capacity.reservedCount
            const { baseIp, prefixLengthFrom, prefixLengthTo } = addressBlock
            const rangeChanged =
                data.baseIp !== baseIp ||
                data.prefixLengthFrom !== prefixLengthFrom ||
                data.prefixLengthTo !== prefixLengthTo

            if (rangeChanged && held > 0) {
                const confirmed = await confirm({
                    title: t`Change the block's range?`,
                    description: plural(held, {
                        one: 'Its addresses are created again. # reservation and its note are lost.',
                        other: 'Its addresses are created again. # reservations and their notes are lost.',
                    }),
                    confirmText: t`Change range`,
                    confirmButton: { variant: 'destructive' },
                })
                if (!confirmed) return
            }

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
            toast.add({ title: t`Block updated`, type: 'success' })
        } catch (e) {
            setFormError(form, e, t`Couldn't save changes`)
        }
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Edit block</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form
                        noValidate
                        onSubmit={form.handleSubmit(submit as any)}
                    >
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <InputForm name={'name'} label={t`Name`} />
                                <TextareaForm
                                    name={'description'}
                                    label={t`Description`}
                                />
                                <div className={'grid gap-4 sm:grid-cols-2'}>
                                    <InputForm
                                        name={'baseIp'}
                                        technical
                                        label={t`Base IP`}
                                        disabled={!!natNetwork}
                                    />
                                    <InputForm
                                        name={'gateway'}
                                        technical
                                        label={t`Gateway`}
                                        disabled={!!natNetwork}
                                    />
                                </div>
                                <div className={'grid grid-cols-2 gap-4'}>
                                    <InputForm
                                        name={'prefixLengthFrom'}
                                        label={t`Source prefix length`}
                                        type={'number'}
                                        min={0}
                                        max={128}
                                        disabled={!!natNetwork}
                                    />
                                    <InputForm
                                        name={'prefixLengthTo'}
                                        label={t`Output prefix length`}
                                        type={'number'}
                                        min={0}
                                        max={128}
                                        disabled={!!natNetwork}
                                    />
                                </div>
                                <GatewayNote />
                                {natNetwork && (
                                    <FieldDescription className={'-mt-2'}>
                                        <Trans>
                                            The range and gateway are{' '}
                                            <bdi>{natName}</bdi>’s subnet in
                                            Proxmox, so they can’t change.
                                        </Trans>
                                    </FieldDescription>
                                )}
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
                                <Trans>Save</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default EditAddressBlockModal

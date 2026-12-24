import { useAddressBlockGroup } from '@/features/ipam/api.ts'
import {
    blockFormFields,
    blockFormSchema,
    updateAddressBlock,
} from '@/features/ipam/blocks/api.ts'
import NetworkFields from '@/features/ipam/components/AddressBlock/NetworkFields.tsx'
import blockCidr from '@/features/ipam/components/AddressBlock/blockCidr.ts'
import { useAddressBlockModal } from '@/features/ipam/hooks/use-address-block-modal.ts'
import { ONE_ADDRESS, toBlockRange } from '@/features/ipam/network.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import { AddressBlock, PaginatedAddressBlocks } from '@/types/address-block.ts'
import { AddressVersion } from '@/types/address.ts'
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

const eachServerGets = ({ version, prefixLengthTo }: AddressBlock) =>
    prefixLengthTo === (version === AddressVersion.IPv6 ? 128 : 32)
        ? ONE_ADDRESS
        : String(prefixLengthTo)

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

    useEffect(() => {
        if (!addressBlock) return

        form.reset({
            name: addressBlock.name || '',
            description: addressBlock.description || '',
            network: blockCidr(addressBlock),
            gateway: addressBlock.gateway || '',
            eachServerGets: eachServerGets(addressBlock),
            macAddress: addressBlock.macAddress || '',
        })
    }, [addressBlock])

    const submit = async (data: z.infer<typeof blockFormSchema>) => {
        try {
            if (!addressBlock) return

            const held = addressBlock.capacity.reservedCount
            const rangeChanged =
                data.network.trim() !== blockCidr(addressBlock) ||
                data.eachServerGets !== eachServerGets(addressBlock)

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
                { ...data, ...toBlockRange(data) }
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
            setFormError(form, e, t`Couldn't save changes`, blockFormFields)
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
                    <form noValidate onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <InputForm name={'name'} label={t`Name`} />
                                <TextareaForm
                                    name={'description'}
                                    label={t`Description`}
                                />
                                <NetworkFields
                                    current={
                                        addressBlock
                                            ? eachServerGets(addressBlock)
                                            : undefined
                                    }
                                    disabled={!!natNetwork}
                                />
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

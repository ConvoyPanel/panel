import { useAddressBlockGroups } from '@/features/ipam/api.ts'
import {
    moveAddressBlock,
    moveAddressBlockSchema,
} from '@/features/ipam/blocks/api.ts'
import blockCidr from '@/features/ipam/components/AddressBlock/blockCidr.ts'
import { useAddressBlockModal } from '@/features/ipam/hooks/use-address-block-modal.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import { PaginatedAddressBlocks } from '@/types/address-block.ts'
import { Mutator } from '@/types/query.ts'
import { isolate } from '@/utils/bidi.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { SelectForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

interface Props {
    addressBlockGroupId: number
    mutate: Mutator<PaginatedAddressBlocks>
}

const MoveAddressBlockModal = ({ addressBlockGroupId, mutate }: Props) => {
    const { t } = useLingui()
    const {
        open,
        data: addressBlock,
        close,
    } = useModal(useAddressBlockModal, 'move')
    const { data: pools, isLoading } = useAddressBlockGroups({ perPage: 100 })
    // A NAT network's pool holds only its own subnet.
    const choices = (pools?.items ?? []).filter(
        pool => pool.id !== addressBlockGroupId && !pool.natNetwork
    )

    const form = useForm({
        resolver: zodResolver(moveAddressBlockSchema),
        defaultValues: { addressBlockGroupId: '' },
    })

    useEffect(() => {
        if (open) form.reset({ addressBlockGroupId: '' })
    }, [open])

    const submit = async (data: z.infer<typeof moveAddressBlockSchema>) => {
        if (!addressBlock) return

        try {
            await moveAddressBlock(addressBlockGroupId, addressBlock.id, data)
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({ title: t`Couldn't move the block`, type: 'error' })
            }

            return
        }

        await mutate(
            current =>
                current && {
                    ...current,
                    items: current.items.filter(
                        item => item.id !== addressBlock.id
                    ),
                },
            false
        )

        const target = choices.find(
            pool => String(pool.id) === data.addressBlockGroupId
        )
        const pool = target && isolate(target.name)
        toast.add({
            title: pool ? t`Block moved to ${pool}` : t`Block moved`,
            type: 'success',
        })
        close()
    }

    const cidr = addressBlock && blockCidr(addressBlock)

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Move {cidr}</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Its addresses move with it and stay assigned to
                            their servers.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <SelectForm
                                    name={'addressBlockGroupId'}
                                    label={t`Pool`}
                                    placeholder={
                                        !isLoading && choices.length === 0
                                            ? t`No other pools`
                                            : t`Select a pool`
                                    }
                                    disabled={isLoading || choices.length === 0}
                                    items={choices.map(pool => ({
                                        value: String(pool.id),
                                        label: pool.name,
                                    }))}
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
                                <Trans>Move</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default MoveAddressBlockModal

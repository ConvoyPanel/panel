import {
    addressBlockGroupSchema,
    updateAddressBlockGroup,
} from '@/features/ipam/api.ts'
import useBlockGroupModalStore from '@/features/ipam/hooks/use-block-group-modal-store.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import { PaginatedAddressBlockGroups } from '@/types/address-block-group.ts'
import { Mutator } from '@/types/query.ts'
import { setFormError } from '@/utils/http.ts'
import { formatNameservers } from '@/utils/nameservers.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect } from 'react'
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
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

interface Props {
    mutate: Mutator<PaginatedAddressBlockGroups>
}

const EditBlockGroupModal = ({ mutate }: Props) => {
    const { t } = useLingui()
    const {
        open,
        data: blockGroup,
        close,
    } = useModal(useBlockGroupModalStore, 'edit')

    const form = useForm({
        resolver: zodResolver(addressBlockGroupSchema),
        defaultValues: {
            name: '',
            description: '',
            nameservers: '',
        },
    })

    useEffect(() => {
        if (!blockGroup) return

        form.reset({
            name: blockGroup.name,
            description: blockGroup.description || '',
            nameservers: formatNameservers(blockGroup.nameservers),
        })
    }, [blockGroup])

    const submit = async (data: z.infer<typeof addressBlockGroupSchema>) => {
        if (!blockGroup) return

        try {
            const updatedBlockGroup = await updateAddressBlockGroup(
                blockGroup.id,
                data
            )

            await mutate(data => {
                if (!data) return

                return {
                    ...data,
                    items: data.items.map(item => {
                        if (item.id === updatedBlockGroup.id) {
                            return updatedBlockGroup
                        }
                        return item
                    }),
                }
            }, false)

            close()
            toast.add({ title: t`Pool updated`, type: 'success' })
        } catch (e) {
            setFormError(form, e, t`Couldn't save changes`)
        }
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Edit pool</Trans>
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
                                <InputForm
                                    name={'nameservers'}
                                    technical
                                    label={t`Nameservers`}
                                    placeholder={'1.1.1.1 1.0.0.1'}
                                    className={'font-mono'}
                                    description={t`For servers whose first address comes from this pool. Up to 3, separated by spaces. Blank uses the node’s, or the ones in Settings.`}
                                />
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
                                <Trans>Save</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default EditBlockGroupModal

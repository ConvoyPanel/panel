import { assignAddress } from '@/features/ipam/blocks/addresses/api.ts'
import ServerPicker from '@/features/ipam/components/AddressBlock/ServerPicker.tsx'
import { AddressBlock } from '@/types/address-block.ts'
import { PaginatedAddresses } from '@/types/address.ts'
import { Mutator } from '@/types/query.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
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
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const schema = z.object({
    address: z
        .string()
        .trim()
        .min(1, { error: () => t`Required` }),
    serverId: z.string().min(1, { error: () => t`Required` }),
})

interface Props {
    block: AddressBlock | undefined
    open: boolean
    onOpenChange: (open: boolean) => void
    /** The address to start on, or null when the block has none free. */
    address: string | null
    mutate: Mutator<PaginatedAddresses>
}

/** Gives a server a free address. The address is already filled in, and can be changed to any other. */
const AssignAddressModal = ({
    block,
    open,
    onOpenChange,
    address,
    mutate,
}: Props) => {
    const form = useForm({
        resolver: zodResolver(schema),
        defaultValues: { address: '', serverId: '' },
    })

    // Only as it opens: a refetch behind the dialog must not replace what was typed.
    useEffect(() => {
        if (open) form.reset({ address: address ?? '', serverId: '' })
    }, [open])

    const submit = async (values: z.infer<typeof schema>) => {
        if (!block) return

        try {
            const { ip } = await assignAddress(
                block.addressBlockGroupId,
                block.id,
                values.address,
                Number(values.serverId)
            )

            await mutate()
            onOpenChange(false)
            toast.add({ title: t`${ip} assigned`, type: 'success' })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: t`Couldn't assign the address`,
                    type: 'error',
                })
            }
        }
    }

    if (!block) {
        return null
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Assign address</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit as any)}>
                        <ResponsiveDialogBody>
                            {address === null ? (
                                <Alert variant={'warning'}>
                                    <AlertTitle>
                                        <Trans>No free addresses</Trans>
                                    </AlertTitle>
                                    <AlertDescription>
                                        <Trans>
                                            Every address in this block is
                                            assigned or reserved.
                                        </Trans>
                                    </AlertDescription>
                                </Alert>
                            ) : (
                                <FieldGroup>
                                    <ServerPicker
                                        addressBlockGroupId={
                                            block.addressBlockGroupId
                                        }
                                    />
                                    <InputForm
                                        name={'address'}
                                        label={t`Address`}
                                        autoComplete={'off'}
                                        autoCapitalize={'off'}
                                        spellCheck={false}
                                    />
                                </FieldGroup>
                            )}
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'sm:mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton disabled={address === null}>
                                <Trans>Assign address</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default AssignAddressModal

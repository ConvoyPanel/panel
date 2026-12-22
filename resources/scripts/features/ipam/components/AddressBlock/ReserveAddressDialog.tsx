import {
    reserveAddress,
    updateAddressNote,
} from '@/features/ipam/blocks/addresses/api.ts'
import { Address, AddressState } from '@/types/address.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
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

const noteSchema = z.object({
    note: z
        .string()
        .trim()
        .max(191, { error: () => t`A note can't exceed 191 characters` }),
})

interface Props {
    addressBlockGroupId: number
    addressBlockId: number
    /** The address to reserve, or a reserved one whose note to change. */
    address: Address | null
    close: () => void
    onSaved: (address: Address) => Promise<void>
}

/** Reserves an address with an optional note, or changes a reserved address's note. */
const ReserveAddressDialog = ({
    addressBlockGroupId,
    addressBlockId,
    address,
    close,
    onSaved,
}: Props) => {
    const isReserved = address?.state === AddressState.Reserved

    const form = useForm({
        resolver: zodResolver(noteSchema),
        defaultValues: { note: '' },
    })

    useEffect(() => {
        if (address) form.reset({ note: address.note ?? '' })
    }, [address])

    const submit = async ({ note }: z.infer<typeof noteSchema>) => {
        if (!address) return

        try {
            const saved = isReserved
                ? await updateAddressNote(
                      addressBlockGroupId,
                      addressBlockId,
                      address.id,
                      note || null
                  )
                : await reserveAddress(
                      addressBlockGroupId,
                      addressBlockId,
                      address.id,
                      note || null
                  )

            await onSaved(saved)
            close()
            toast.add({
                title: isReserved ? t`Note saved` : t`Address reserved`,
                type: 'success',
            })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: isReserved
                        ? t`Couldn't save the note`
                        : t`Couldn't reserve the address`,
                    type: 'error',
                })
            }
        }
    }

    const ip = address?.ip

    return (
        <ResponsiveDialog
            open={!!address}
            onOpenChange={open => !open && close()}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        {isReserved ? (
                            <Trans>Note for {ip}</Trans>
                        ) : (
                            <Trans>Reserve {ip}</Trans>
                        )}
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody>
                            <InputForm
                                name={'note'}
                                label={t`Note`}
                                placeholder={t`Router, held for a customer`}
                                description={t`Optional. Cleared when the address is released.`}
                                autoComplete={'off'}
                            />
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
                                {isReserved ? (
                                    <Trans>Save</Trans>
                                ) : (
                                    <Trans>Reserve</Trans>
                                )}
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default ReserveAddressDialog

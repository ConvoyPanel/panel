import {
    addressQueries,
    updateAddress,
} from '@/features/ipam/blocks/addresses/api.ts'
import { addressBlockQueries } from '@/features/ipam/blocks/api.ts'
import ServerPicker from '@/features/ipam/components/AddressBlock/ServerPicker.tsx'
import { AddressBlock } from '@/types/address-block.ts'
import { PaginatedAddresses } from '@/types/address.ts'
import { Mutator } from '@/types/query.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { SelectForm } from '@/components/ui/Forms'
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

/**
 * How many free addresses the picker offers. The default answer is the first one; the list exists
 * so an operator who wants a particular address is not sent back to the table to find it.
 */
const CHOICES = 50

const schema = z.object({
    addressId: z.string().min(1, { error: () => t`Required` }),
    serverId: z.string().min(1, { error: () => t`Required` }),
})

interface Props {
    block: AddressBlock | undefined
    mutate: Mutator<PaginatedAddresses>
}

/**
 * Assignment the way round an operator performs it: "this server needs an
 * address". The dialog asks for the server and starts the address on the
 * block's next free one.
 */
const AssignAddressModal = ({ block, mutate }: Props) => {
    const [open, setOpen] = useState(false)

    const groupId = block?.addressBlockGroupId
    const blockId = block?.id

    // Fetched only while the dialog is open: it is a snapshot of what is free right now, and
    // holding it warm behind a closed dialog would just go stale.
    const { data: free, isLoading } = useQuery({
        ...addressQueries.list(
            groupId!,
            blockId!,
            {
                page: 1,
                perPage: CHOICES,
                filters: { state: 'available' },
            },
            []
        ),
        enabled: open && !!groupId && !!blockId,
    })

    const choices = free?.items ?? []
    const next = choices[0]

    const form = useForm({
        resolver: zodResolver(schema),
        defaultValues: { addressId: '', serverId: '' },
    })

    // The default is the next free address, but only until the operator picks another: re-applying
    // it on every refetch would drag their choice back to the top of the list.
    useEffect(() => {
        if (!next || form.getValues('addressId')) return

        form.setValue('addressId', String(next.id))
    }, [next, form])

    const submit = async (values: z.infer<typeof schema>) => {
        if (!groupId || !blockId) return

        try {
            await updateAddress(
                groupId,
                blockId,
                Number(values.addressId),
                Number(values.serverId)
            )

            await mutate()
            // The block's counts and its map both moved.
            await Promise.all([
                queryClient.invalidateQueries({
                    queryKey: addressBlockQueries.detail(groupId, blockId)
                        .queryKey,
                }),
                queryClient.invalidateQueries({
                    queryKey: addressQueries.all(groupId, blockId),
                }),
            ])

            setOpen(false)
            toast.add({ title: t`Address assigned`, type: 'success' })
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
        <ResponsiveDialog
            open={open}
            onOpenChange={setOpen}
            onOpenChangeComplete={next =>
                !next && form.reset({ addressId: '', serverId: '' })
            }
        >
            <ResponsiveDialogTrigger
                render={
                    <Button>
                        <Trans>Assign address</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Assign address</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit as any)}>
                        <ResponsiveDialogBody>
                            {!isLoading && !next ? (
                                <Alert variant={'warning'}>
                                    <AlertTitle>
                                        <Trans>No free addresses</Trans>
                                    </AlertTitle>
                                    <AlertDescription>
                                        <Trans>
                                            Release a reserved address or
                                            generate more.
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
                                    <SelectForm
                                        name={'addressId'}
                                        label={t`Address`}
                                        disabled={isLoading}
                                        items={choices.map(address => ({
                                            value: String(address.id),
                                            label: address.ip,
                                        }))}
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
                            <FormButton disabled={!next}>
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

import {
    addressBlockSchema,
    createAddressBlock,
} from '@/features/ipam/blocks/api.ts'
import GatewayNote from '@/features/ipam/components/AddressBlock/GatewayNote.tsx'
import useAfterClose from '@/hooks/use-after-close.ts'
import { PaginatedAddressBlocks } from '@/types/address-block.ts'
import { AddressVersion } from '@/types/address.ts'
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
import {
    Form,
    FormButton,
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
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
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

interface Props {
    addressBlockGroupId: number
    mutate: Mutator<PaginatedAddressBlocks>
}

const CreateAddressBlockModal = ({ addressBlockGroupId, mutate }: Props) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)

    const form = useForm({
        resolver: zodResolver(addressBlockSchema),
        defaultValues: {
            name: '',
            description: '',
            version: AddressVersion.IPv4,
            baseIp: '',
            gateway: '',
            macAddress: '',
            prefixLengthFrom: 24,
            // Hand out individual addresses by default. Defaulting the output prefix to the source
            // prefix builds a block with exactly one unit — the whole /24 delegated at once — which
            // is a real configuration but not the one most operators are reaching for.
            prefixLengthTo: 32,
        },
    })

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const submit = async (data: z.infer<typeof addressBlockSchema>) => {
        try {
            const addressBlock = await createAddressBlock(
                addressBlockGroupId,
                data
            )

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
            setFormError(form, e, t`Couldn't add the block`)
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
                                <FormField
                                    name={'version'}
                                    render={({ field }) => (
                                        <FormItem>
                                            <FormLabel>
                                                <Trans>Version</Trans>
                                            </FormLabel>
                                            <FormControl>
                                                <SegmentedControl<AddressVersion>
                                                    size={'lg'}
                                                    value={field.value}
                                                    onValueChange={
                                                        field.onChange
                                                    }
                                                    aria-label={t`Version`}
                                                >
                                                    <SegmentedControlItem
                                                        value={
                                                            AddressVersion.IPv4
                                                        }
                                                    >
                                                        IPv4
                                                    </SegmentedControlItem>
                                                    <SegmentedControlItem
                                                        value={
                                                            AddressVersion.IPv6
                                                        }
                                                    >
                                                        IPv6
                                                    </SegmentedControlItem>
                                                </SegmentedControl>
                                            </FormControl>
                                            <FormMessage />
                                        </FormItem>
                                    )}
                                />
                                <div className={'grid gap-4 sm:grid-cols-2'}>
                                    <InputForm
                                        name={'baseIp'}
                                        technical
                                        label={t`Base IP`}
                                    />
                                    <InputForm
                                        name={'gateway'}
                                        technical
                                        label={t`Gateway`}
                                    />
                                </div>
                                <div className={'grid grid-cols-2 gap-4'}>
                                    <InputForm
                                        name={'prefixLengthFrom'}
                                        label={t`Source prefix length`}
                                        type={'number'}
                                        min={0}
                                        max={128}
                                    />
                                    <InputForm
                                        name={'prefixLengthTo'}
                                        label={t`Output prefix length`}
                                        type={'number'}
                                        min={0}
                                        max={128}
                                    />
                                </div>
                                <GatewayNote />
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

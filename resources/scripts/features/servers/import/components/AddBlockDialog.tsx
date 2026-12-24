import {
    addressBlockGroupQueries,
    attachNode,
    useAddressBlockGroups,
} from '@/features/ipam/api.ts'
import {
    addressBlockSchema,
    createAddressBlock,
} from '@/features/ipam/blocks/api.ts'
import { AddressVersion } from '@/types/address.ts'
import { getApiErrorMessage, setFormError } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import { Label } from '@/components/ui/Label'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'
import { toast } from '@/components/ui/Toast'

import type { ImportAddress, ImportPreview } from '../api'
import { networkAddress } from '../form'

interface Props {
    address: ImportAddress | null
    preview: ImportPreview
    onClose: () => void
    /** After the block is added, so the preview can be read again. */
    onAdded: () => Promise<unknown>
}

type BlockValues = z.infer<typeof addressBlockSchema>

const defaultsFor = (address: ImportAddress): BlockValues => {
    const base = networkAddress(address.ip, address.prefixLength)
    const isV6 = address.version === 'ipv6'

    return {
        name: `${base}/${address.prefixLength}`.slice(0, 40),
        description: '',
        version: isV6 ? AddressVersion.IPv6 : AddressVersion.IPv4,
        baseIp: base,
        gateway: address.gateway ?? '',
        macAddress: '',
        prefixLengthFrom: address.prefixLength,
        // One address per server, as the IPAM dialog defaults to.
        prefixLengthTo: isV6 ? 128 : 32,
    }
}

const AddBlockForm = ({
    address,
    preview,
    onClose,
    onAdded,
}: Props & { address: ImportAddress }) => {
    const { t } = useLingui()
    const { bridge } = preview
    const { data: pools } = useAddressBlockGroups({ perPage: 100 })
    const attached = new Set(preview.pools.map(pool => pool.id))
    // The bridge's own pools first: a block there needs nothing else.
    const options = [...(pools?.items ?? [])].sort(
        (a, b) => Number(attached.has(b.id)) - Number(attached.has(a.id))
    )
    const [poolId, setPoolId] = useState<number | null>(
        preview.pools[0]?.id ?? null
    )
    const [poolError, setPoolError] = useState<string | null>(null)

    const form = useForm<BlockValues>({
        resolver: zodResolver(addressBlockSchema) as never,
        defaultValues: defaultsFor(address),
    })

    const submit = async (values: BlockValues) => {
        if (poolId === null) {
            setPoolError(t`Required`)

            return
        }

        try {
            await createAddressBlock(poolId, values)
        } catch (e) {
            setFormError(form, e, t`Couldn't add the block`)

            return
        }

        // A block only counts for the guest once its pool reaches the bridge.
        if (!attached.has(poolId) && preview.networkInterfaceId !== null) {
            try {
                await attachNode(poolId, preview.networkInterfaceId)
            } catch (e) {
                toast.add({
                    title: getApiErrorMessage(
                        e,
                        t`Added the block, but couldn't attach its pool to ${bridge}`
                    ),
                    type: 'error',
                })
            }
        }

        await queryClient.invalidateQueries({
            queryKey: addressBlockGroupQueries.all(),
        })
        await onAdded()
        toast.add({ title: t`Block added`, type: 'success' })
        onClose()
    }

    return (
        <Form {...form}>
            <form noValidate onSubmit={form.handleSubmit(submit)}>
                <ResponsiveDialogBody>
                    <FieldGroup>
                        <div className={'flex flex-col gap-2'}>
                            <Label htmlFor={'import-block-pool'}>
                                <Trans>Pool</Trans>
                            </Label>
                            <Select
                                items={options.map(pool => ({
                                    value: pool.id,
                                    label: pool.name,
                                }))}
                                // Until the pools are in, there is no name for
                                // it and the field would show its id.
                                value={
                                    options.some(pool => pool.id === poolId)
                                        ? poolId
                                        : null
                                }
                                onValueChange={value => {
                                    setPoolId(value as number)
                                    setPoolError(null)
                                }}
                            >
                                <SelectTrigger
                                    id={'import-block-pool'}
                                    className={'w-full'}
                                    aria-invalid={poolError !== null}
                                >
                                    <SelectValue
                                        placeholder={t`Select a pool`}
                                    />
                                </SelectTrigger>
                                <SelectContent alignItemWithTrigger={false}>
                                    {options.map(pool => (
                                        <SelectItem
                                            key={pool.id}
                                            value={pool.id}
                                        >
                                            <span className={'truncate'}>
                                                {pool.name}
                                            </span>
                                            {!attached.has(pool.id) && (
                                                <span
                                                    className={
                                                        'text-muted-foreground ml-auto pl-3'
                                                    }
                                                >
                                                    <Trans>
                                                        Attaches to {bridge}
                                                    </Trans>
                                                </span>
                                            )}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {poolError && (
                                <p className={'text-hint text-danger-text'}>
                                    {poolError}
                                </p>
                            )}
                        </div>
                        <InputForm name={'name'} label={t`Name`} />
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
                    <FormButton pendingLabel={t`Adding`}>
                        <Trans>Add block</Trans>
                    </FormButton>
                </ResponsiveDialogFooter>
            </form>
        </Form>
    )
}

/** A block for an address no block covers, prefilled from the guest. */
const AddBlockDialog = (props: Props) => {
    const ip = props.address?.ip

    return (
        <ResponsiveDialog
            open={props.address !== null}
            onOpenChange={open => !open && props.onClose()}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Add a block for {ip}</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                {props.address && (
                    <AddBlockForm
                        key={props.address.ip}
                        {...props}
                        address={props.address}
                    />
                )}
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default AddBlockDialog

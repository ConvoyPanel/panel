import { useAddServerAddresses } from '@/features/servers/addresses/api.ts'
import AddressChecklist from '@/features/servers/addresses/components/AddressChecklist.tsx'
import type { Address } from '@/types/address.ts'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { AxiosError } from 'axios'
import { useEffect, useState } from 'react'

import { Button } from '@/components/ui/Button'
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
    serverId: number
    nodeId: number
    networkInterfaceId: number | null
    /** The server's own VLAN tag, for the pools that serve it on the bridge. */
    vlanTag: number | null
    open: boolean
    onOpenChange: (open: boolean) => void
}

/** The first message of a 422 or 409, which names the address at fault. */
const errorMessage = (error: unknown): string | null => {
    if (!(error instanceof AxiosError)) return null

    const errors = error.response?.data?.errors as
        | Record<string, string[]>
        | undefined
    const first = errors ? Object.values(errors)[0]?.[0] : undefined

    return first ?? error.response?.data?.message ?? null
}

const AddServerAddressesModal = ({
    serverId,
    nodeId,
    networkInterfaceId,
    vlanTag,
    open,
    onOpenChange,
}: Props) => {
    const { t } = useLingui()
    const add = useAddServerAddresses(serverId)
    const [picked, setPicked] = useState<Address[]>([])
    const [error, setError] = useState<string | null>(null)

    useEffect(() => {
        if (open) {
            setPicked([])
            setError(null)
        }
    }, [open])

    const count = picked.length

    const submit = async () => {
        setError(null)

        const ip = picked[0]?.ip

        try {
            await add.mutateAsync(picked.map(address => address.id))
            toast.add({
                title:
                    count === 1
                        ? t`Added ${ip}`
                        : plural(count, {
                              one: 'Added # address',
                              other: 'Added # addresses',
                          }),
                description: t`Cloud-init only sets up the primary address of each version. Add any other in the server’s operating system.`,
                type: 'success',
            })
            onOpenChange(false)
        } catch (e) {
            const message = errorMessage(e)
            if (message) setError(message)
            else
                toast.add({
                    title: t`Couldn't add the addresses`,
                    type: 'error',
                })
        }
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Add IP addresses</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        {networkInterfaceId
                            ? t`Free addresses in the pools on this server’s network interface.`
                            : t`Free addresses in the pools on this server’s node.`}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogBody className={'space-y-2'}>
                    <AddressChecklist
                        // Short enough that the dialog, or the drawer on a
                        // phone, never scrolls around the list.
                        listClassName={
                            'max-h-[clamp(7rem,calc(100dvh-25rem),16rem)] md:max-h-[clamp(7rem,calc(100dvh-16rem),16rem)]'
                        }
                        nodeId={nodeId}
                        networkInterfaceId={networkInterfaceId}
                        vlanTag={vlanTag}
                        value={picked}
                        onChange={next => {
                            setPicked(next)
                            setError(null)
                        }}
                    />
                    {error && (
                        <p
                            className={'text-destructive text-sm'}
                            role={'alert'}
                        >
                            {error}
                        </p>
                    )}
                </ResponsiveDialogBody>
                <ResponsiveDialogFooter className={'mt-4'}>
                    <ResponsiveDialogClose
                        render={
                            <Button variant={'ghost'} type={'button'}>
                                <Trans>Cancel</Trans>
                            </Button>
                        }
                    />
                    <Button
                        onClick={() => void submit()}
                        disabled={picked.length === 0}
                        loading={add.isPending}
                    >
                        {count > 1
                            ? plural(count, {
                                  one: 'Add # address',
                                  other: 'Add # addresses',
                              })
                            : t`Add address`}
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default AddServerAddressesModal

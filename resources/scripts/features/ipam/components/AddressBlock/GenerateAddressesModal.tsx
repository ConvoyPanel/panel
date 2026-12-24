import { generateAddresses } from '@/features/ipam/blocks/addresses/api.ts'
import { addressCapacity } from '@/features/ipam/capacity.ts'
import blockCidr from '@/features/ipam/components/AddressBlock/blockCidr.ts'
import { AddressBlock } from '@/types/address-block.ts'
import { PaginatedAddresses } from '@/types/address.ts'
import { Mutator } from '@/types/query.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import {
    ResponsiveDialog,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

interface Props {
    block: AddressBlock | undefined
    mutate: Mutator<PaginatedAddresses>
}

/**
 * Creates the addresses a block is missing. A new block has all of them, so
 * this is for one from before that, or one whose addresses were deleted.
 */
const GenerateAddressesModal = ({ block, mutate }: Props) => {
    const [open, setOpen] = useState(false)
    const view = block ? addressCapacity(block.capacity) : null

    const { mutate: trigger, isPending } = useMutation({
        mutationFn: () =>
            generateAddresses(block!.addressBlockGroupId, block!.id),
        onSuccess: async result => {
            await mutate()
            setOpen(false)

            toast.add({
                title: plural(
                    { count: result.createdCount },
                    {
                        one: 'Generated # address',
                        other: 'Generated # addresses',
                    }
                ),
                type: 'success',
            })
        },
        onError: () => {
            toast.add({ title: t`Couldn't generate addresses`, type: 'error' })
        },
    })

    // Nothing to offer once every address exists, nor in a block that creates them on demand.
    if (!block || !view || (!open && (view.isSparse || view.ungenerated < 1))) {
        return null
    }

    const cidr = blockCidr(block)

    return (
        <ResponsiveDialog open={open} onOpenChange={setOpen}>
            <ResponsiveDialogTrigger
                render={
                    <Button variant={'outline'}>
                        <Trans>Generate addresses</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Generate addresses</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        {plural(
                            { count: view.ungenerated },
                            {
                                one: `Generating creates the # address ${cidr} doesn't have yet. The network, broadcast and gateway addresses are created reserved.`,
                                other: `Generating creates the # addresses ${cidr} doesn't have yet. The network, broadcast and gateway addresses are created reserved.`,
                            }
                        )}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose
                        render={
                            <Button variant={'ghost'} type={'button'}>
                                <Trans>Cancel</Trans>
                            </Button>
                        }
                    />
                    <Button onClick={() => trigger()} loading={isPending}>
                        <Trans>Generate addresses</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default GenerateAddressesModal

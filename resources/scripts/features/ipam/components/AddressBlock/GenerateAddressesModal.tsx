import {
    addressQueries,
    generateAddresses,
} from '@/features/ipam/blocks/addresses/api.ts'
import { addressBlockQueries } from '@/features/ipam/blocks/api.ts'
import { addressCapacity } from '@/features/ipam/capacity.ts'
import blockCidr from '@/features/ipam/components/AddressBlock/blockCidr.ts'
import { AddressBlock } from '@/types/address-block.ts'
import { PaginatedAddresses } from '@/types/address.ts'
import { Mutator } from '@/types/query.ts'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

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
 * Generating a block's addresses. The result toast reports `remaining`, since
 * a large block is written one batch per run, and a sparse block says it has
 * nothing to generate rather than "Generated 0 addresses", which reads as a
 * failure.
 */
const GenerateAddressesModal = ({ block, mutate }: Props) => {
    const [open, setOpen] = useState(false)
    const view = block ? addressCapacity(block.capacity) : null

    const { mutate: trigger, isPending } = useMutation({
        mutationFn: () =>
            generateAddresses(block!.addressBlockGroupId, block!.id),
        onSuccess: async result => {
            await mutate()
            await Promise.all([
                // The block's own counts moved, and they are what the header meter draws.
                queryClient.invalidateQueries({
                    queryKey: addressBlockQueries.detail(
                        block!.addressBlockGroupId,
                        block!.id
                    ).queryKey,
                }),
                /*
                 * Generation is the one action that turns ungenerated cells into addresses, so the
                 * grid is exactly what the reader is watching while it runs. `all` covers both the
                 * list and the map.
                 */
                queryClient.invalidateQueries({
                    queryKey: addressQueries.all(
                        block!.addressBlockGroupId,
                        block!.id
                    ),
                }),
            ])

            setOpen(false)

            if (result.sparse) {
                toast.add({
                    title: 'Nothing to generate',
                    description:
                        'Addresses in this block are created as they are assigned.',
                    type: 'info',
                })

                return
            }

            toast.add({
                title: `Generated ${result.createdCount.toLocaleString()} addresses`,
                description: result.isComplete
                    ? undefined
                    : `${result.remaining.toLocaleString()} left. Generate again to continue.`,
                type: 'success',
            })
        },
        onError: () => {
            toast.add({ title: "Couldn't generate addresses", type: 'error' })
        },
    })

    if (!block || !view) {
        return null
    }

    const nothingToDo = view.isSparse || view.ungenerated < 1

    return (
        <ResponsiveDialog open={open} onOpenChange={setOpen}>
            <ResponsiveDialogTrigger
                render={
                    <Button variant={'outline'} disabled={nothingToDo}>
                        Generate addresses
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        Generate addresses
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        Generating creates the{' '}
                        {view.ungenerated.toLocaleString()} addresses{' '}
                        {blockCidr(block)} doesn't have yet. The network,
                        broadcast and gateway addresses are created reserved.
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose
                        render={
                            <Button variant={'ghost'} type={'button'}>
                                Cancel
                            </Button>
                        }
                    />
                    <Button onClick={() => trigger()} loading={isPending}>
                        Generate addresses
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default GenerateAddressesModal

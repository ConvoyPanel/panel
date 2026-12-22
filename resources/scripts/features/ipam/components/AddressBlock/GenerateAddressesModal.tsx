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
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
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
                    title: t`Nothing to generate`,
                    description: t`Addresses in this block are created as they are assigned.`,
                    type: 'info',
                })

                return
            }

            toast.add({
                title: plural(
                    { count: result.createdCount },
                    {
                        one: 'Generated # address',
                        other: 'Generated # addresses',
                    }
                ),
                description: result.isComplete
                    ? undefined
                    : plural(
                          { count: result.remaining },
                          {
                              one: '# left. Generate again to continue.',
                              other: '# left. Generate again to continue.',
                          }
                      ),
                type: 'success',
            })
        },
        onError: () => {
            toast.add({ title: t`Couldn't generate addresses`, type: 'error' })
        },
    })

    if (!block || !view) {
        return null
    }

    const cidr = blockCidr(block)
    const nothingToDo = view.isSparse || view.ungenerated < 1

    return (
        <ResponsiveDialog open={open} onOpenChange={setOpen}>
            <ResponsiveDialogTrigger
                render={
                    <Button variant={'outline'} disabled={nothingToDo}>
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

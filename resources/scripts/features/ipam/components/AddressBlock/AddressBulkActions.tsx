import {
    AddressBulkAction,
    bulkAddresses,
} from '@/features/ipam/blocks/addresses/api.ts'
import { addressBlockQueries } from '@/features/ipam/blocks/api.ts'
import { AddressStateKind } from '@/features/ipam/components/AddressStateLabel.tsx'
import { PaginatedAddresses } from '@/types/address.ts'
import { Mutator } from '@/types/query.ts'
import { useMutation } from '@tanstack/react-query'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

/**
 * The selection, reduced to what the actions need.
 *
 * Both callers select the same things by different routes — checkboxes in the table, cells on the
 * map — and neither has a reason to hand over whole address records just so this can re-derive a
 * state it was already told.
 */
export interface AddressSelection {
    id: number
    kind: AddressStateKind
}

interface Props {
    selection: AddressSelection[]
    addressBlockGroupId: number
    addressBlockId: number
    mutate: Mutator<PaginatedAddresses>
}

const VERBS: Record<
    AddressBulkAction,
    { verb: string; done: string; none: string }
> = {
    reserve: {
        verb: 'reserve',
        done: 'reserved',
        none: 'None of those could be reserved',
    },
    release: {
        verb: 'release',
        done: 'released',
        none: 'None of those could be released',
    },
    delete: {
        verb: 'delete',
        done: 'deleted',
        none: 'None of those could be deleted',
    },
}

const plural = (count: number) => (count === 1 ? 'address' : 'addresses')

// Bulk delete leaves assigned addresses alone.
const isDeletable = (entry: AddressSelection) => entry.kind !== 'assigned'

/**
 * The buttons inside the table's selection bar and the map's footer. Which
 * buttons appear follows the selection: there is no point offering Release
 * when nothing selected is held.
 */
const AddressBulkActions = ({
    selection,
    addressBlockGroupId,
    addressBlockId,
    mutate,
}: Props) => {
    const confirm = useConfirmationStore(state => state.confirm)

    const { mutate: run, isPending } = useMutation({
        mutationFn: ({ action }: { action: AddressBulkAction }) =>
            bulkAddresses(
                addressBlockGroupId,
                addressBlockId,
                action,
                selection.map(entry => entry.id)
            ),
        onSuccess: async result => {
            await mutate()
            // The block's counts moved, and they are what the header meter draws.
            await queryClient.invalidateQueries({
                queryKey: addressBlockQueries.detail(
                    addressBlockGroupId,
                    addressBlockId
                ).queryKey,
            })

            const verb = VERBS[result.action]

            toast.add({
                title:
                    result.affected > 0
                        ? `${result.affected.toLocaleString()} ${plural(result.affected)} ${verb.done}`
                        : verb.none,
                // Skipped rows are the normal case, not an error: a selection dragged over a table
                // will contain system reservations and assigned addresses, and saying nothing about
                // them leaves the operator counting rows to work out what happened.
                description:
                    result.skipped > 0
                        ? `Skipped ${result.skipped.toLocaleString()} ${plural(result.skipped)} that can't be ${verb.done}.`
                        : undefined,
                type: result.affected > 0 ? 'success' : 'info',
            })
        },
        onError: (_, { action }) =>
            toast.add({
                title: `Couldn't ${VERBS[action].verb} the addresses`,
                type: 'error',
            }),
    })

    const remove = async () => {
        const count = selection.filter(isDeletable).length
        const confirmed = await confirm({
            title: `Delete ${count.toLocaleString()} ${plural(count)}?`,
            description:
                'Deleting these addresses removes them from the block. Assigned addresses are skipped.',
            confirmText: 'Delete',
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) run({ action: 'delete' })
    }

    const canReserve = selection.some(entry => entry.kind === 'available')
    const canRelease = selection.some(entry => entry.kind === 'reserved')
    const canDelete = selection.some(isDeletable)

    // Every address in the selection is assigned: say why there are no
    // buttons rather than leave "6 selected" beside an empty space.
    if (!canReserve && !canRelease && !canDelete) {
        return selection.length > 0 ? (
            <span className={'text-hint text-muted-foreground'}>
                All assigned to servers
            </span>
        ) : null
    }

    return (
        <>
            {canReserve && (
                <Button
                    size={'sm'}
                    variant={'outline'}
                    loading={isPending}
                    onClick={() => run({ action: 'reserve' })}
                >
                    Reserve
                </Button>
            )}
            {canRelease && (
                <Button
                    size={'sm'}
                    variant={'outline'}
                    loading={isPending}
                    onClick={() => run({ action: 'release' })}
                >
                    Release
                </Button>
            )}
            {canDelete && (
                <Button
                    size={'sm'}
                    variant={'destructiveOutline'}
                    loading={isPending}
                    onClick={remove}
                >
                    Delete
                </Button>
            )}
        </>
    )
}

export default AddressBulkActions

import {
    AddressBulkAction,
    bulkAddresses,
} from '@/features/ipam/blocks/addresses/api.ts'
import { addressBlockQueries } from '@/features/ipam/blocks/api.ts'
import { AddressStateKind } from '@/features/ipam/components/AddressStateLabel.tsx'
import { PaginatedAddresses } from '@/types/address.ts'
import { Mutator } from '@/types/query.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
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

const OUTCOMES: Record<
    AddressBulkAction,
    {
        done: (count: number) => string
        none: () => string
        skipped: (count: number) => string
        failed: () => string
    }
> = {
    reserve: {
        done: count =>
            plural(count, {
                one: '# address reserved',
                other: '# addresses reserved',
            }),
        none: () => t`None of those could be reserved`,
        skipped: count =>
            plural(count, {
                one: "Skipped # address that can't be reserved.",
                other: "Skipped # addresses that can't be reserved.",
            }),
        failed: () => t`Couldn't reserve the addresses`,
    },
    release: {
        done: count =>
            plural(count, {
                one: '# address released',
                other: '# addresses released',
            }),
        none: () => t`None of those could be released`,
        skipped: count =>
            plural(count, {
                one: "Skipped # address that can't be released.",
                other: "Skipped # addresses that can't be released.",
            }),
        failed: () => t`Couldn't release the addresses`,
    },
    delete: {
        done: count =>
            plural(count, {
                one: '# address deleted',
                other: '# addresses deleted',
            }),
        none: () => t`None of those could be deleted`,
        skipped: count =>
            plural(count, {
                one: "Skipped # address that can't be deleted.",
                other: "Skipped # addresses that can't be deleted.",
            }),
        failed: () => t`Couldn't delete the addresses`,
    },
}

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

            const outcome = OUTCOMES[result.action]

            toast.add({
                title:
                    result.affected > 0
                        ? outcome.done(result.affected)
                        : outcome.none(),
                // Skipped rows are the normal case, not an error: a selection dragged over a table
                // will contain system reservations and assigned addresses, and saying nothing about
                // them leaves the operator counting rows to work out what happened.
                description:
                    result.skipped > 0
                        ? outcome.skipped(result.skipped)
                        : undefined,
                type: result.affected > 0 ? 'success' : 'info',
            })
        },
        onError: (_, { action }) =>
            toast.add({
                title: OUTCOMES[action].failed(),
                type: 'error',
            }),
    })

    const remove = async () => {
        const count = selection.filter(isDeletable).length
        const confirmed = await confirm({
            title: plural(count, {
                one: 'Delete # address?',
                other: 'Delete # addresses?',
            }),
            description: t`Assigned addresses are skipped.`,
            confirmText: t`Delete`,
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
                <Trans>All assigned to servers</Trans>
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
                    <Trans>Reserve</Trans>
                </Button>
            )}
            {canRelease && (
                <Button
                    size={'sm'}
                    variant={'outline'}
                    loading={isPending}
                    onClick={() => run({ action: 'release' })}
                >
                    <Trans>Release</Trans>
                </Button>
            )}
            {canDelete && (
                <Button
                    size={'sm'}
                    variant={'destructiveOutline'}
                    loading={isPending}
                    onClick={remove}
                >
                    <Trans>Delete</Trans>
                </Button>
            )}
        </>
    )
}

export default AddressBulkActions

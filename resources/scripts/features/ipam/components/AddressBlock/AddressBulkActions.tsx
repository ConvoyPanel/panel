import {
    AddressBulkAction,
    bulkAddresses,
    reserveAddresses,
} from '@/features/ipam/blocks/addresses/api.ts'
import { AddressMapState } from '@/types/address-map.ts'
import { PaginatedAddresses } from '@/types/address.ts'
import { Mutator } from '@/types/query.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { Input } from '@/components/ui/Input'
import { toast } from '@/components/ui/Toast'

/** The selection, reduced to what the actions need, whether it came from the table or the map. */
export interface AddressSelection {
    /** Null for an address with no row yet, which can only be reserved. */
    id: number | null
    ip: string
    kind: AddressMapState
}

interface Props {
    selection: AddressSelection[]
    addressBlockGroupId: number
    addressBlockId: number
    mutate: Mutator<PaginatedAddresses>
    onDone?: () => void
    /** The map's version: a note beside Reserve, how many each button acts on, and no Delete on demand. */
    map?: { autoFocusNote: boolean; canDelete: boolean }
}

type Action = AddressBulkAction | 'reserve'

const OUTCOMES: Record<
    Action,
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

const isFree = ({ kind }: AddressSelection) =>
    kind === 'available' || kind === 'ungenerated'

// Bulk delete leaves assigned addresses alone.
const isDeletable = ({ id, kind }: AddressSelection) =>
    id !== null && kind !== 'assigned'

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
    onDone,
    map,
}: Props) => {
    const confirm = useConfirmationStore(state => state.confirm)
    const [note, setNote] = useState('')

    const send = ({ action }: { action: Action }) =>
        action === 'reserve'
            ? reserveAddresses(
                  addressBlockGroupId,
                  addressBlockId,
                  selection.filter(isFree).map(entry => entry.ip),
                  note.trim() || null
              )
            : bulkAddresses(
                  addressBlockGroupId,
                  addressBlockId,
                  action,
                  selection
                      .filter(entry =>
                          // The map's button says how many it releases, so it sends only those.
                          map && action === 'release'
                              ? entry.kind === 'reserved'
                              : true
                      )
                      .map(entry => entry.id)
                      .filter(id => id !== null)
              )

    const showOutcome = async (result: Awaited<ReturnType<typeof send>>) => {
        await mutate()
        onDone?.()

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
    }

    const {
        mutate: run,
        isPending,
        variables,
    } = useMutation({
        mutationFn: send,
        onSuccess: showOutcome,
        onError: (error, { action }) =>
            toast.add({
                title: OUTCOMES[action].failed(),
                description: getApiErrorMessage(error, '') || undefined,
                type: 'error',
            }),
    })

    const remove = async () => {
        const count = selection.filter(isDeletable).length
        let result: Awaited<ReturnType<typeof send>> | undefined

        await confirm({
            title: plural(count, {
                one: 'Delete # address?',
                other: 'Delete # addresses?',
            }),
            description: t`Assigned addresses are skipped.`,
            confirmText: t`Delete`,
            confirmButton: { variant: 'destructive' },
            action: async () => {
                result = await send({ action: 'delete' })
            },
            actionError: OUTCOMES.delete.failed(),
        })

        if (result) await showOutcome(result)
    }

    const free = selection.filter(isFree).length
    const held = selection.filter(entry => entry.kind === 'reserved').length
    const canDelete = (map?.canDelete ?? true) && selection.some(isDeletable)
    const isRunning = (action: Action) =>
        isPending && variables.action === action

    // Every address in the selection is assigned: say why there are no
    // buttons rather than leave "6 selected" beside an empty space.
    if (!free && !held && !canDelete) {
        return selection.length > 0 && !map ? (
            <span className={'text-hint text-muted-foreground'}>
                <Trans>All assigned to servers</Trans>
            </span>
        ) : null
    }

    return (
        <>
            {free > 0 && (
                // `display: contents`, so the field and its button wrap with the others.
                <form
                    noValidate
                    className={'contents'}
                    onSubmit={event => {
                        event.preventDefault()
                        if (!isPending) run({ action: 'reserve' })
                    }}
                >
                    {map && (
                        <Input
                            value={note}
                            onChange={event => setNote(event.target.value)}
                            autoFocus={map.autoFocusNote}
                            maxLength={191}
                            autoComplete={'off'}
                            placeholder={t`Note (optional)`}
                            aria-label={t`Note`}
                            className={
                                'h-7 w-auto min-w-32 flex-1 px-2.5 sm:w-40 sm:flex-none'
                            }
                        />
                    )}
                    <Button
                        type={'submit'}
                        size={'sm'}
                        variant={map ? 'default' : 'outline'}
                        disabled={isPending}
                        loading={isRunning('reserve')}
                    >
                        {map && free > 1
                            ? plural(free, {
                                  one: 'Reserve #',
                                  other: 'Reserve #',
                              })
                            : t`Reserve`}
                    </Button>
                </form>
            )}
            {held > 0 && (
                <Button
                    size={'sm'}
                    variant={'outline'}
                    disabled={isPending}
                    loading={isRunning('release')}
                    onClick={() => run({ action: 'release' })}
                >
                    {map && held > 1
                        ? plural(held, {
                              one: 'Release #',
                              other: 'Release #',
                          })
                        : t`Release`}
                </Button>
            )}
            {canDelete && (
                <Button
                    size={'sm'}
                    variant={'destructiveOutline'}
                    disabled={isPending}
                    loading={isRunning('delete')}
                    onClick={remove}
                >
                    <Trans>Delete</Trans>
                </Button>
            )}
        </>
    )
}

export default AddressBulkActions

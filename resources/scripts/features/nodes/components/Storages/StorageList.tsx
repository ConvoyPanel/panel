import StorageSummary from '@/features/nodes/components/Storages/StorageSummary.tsx'
import useStoragesModalStore from '@/features/nodes/hooks/use-storages-modal-store.ts'
import {
    type StorageCapacityView,
    storageCapacity,
} from '@/features/nodes/storages/capacity.ts'
import { NodeStorage } from '@/features/nodes/types.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import { cn } from '@/utils'
import { Link } from '@tanstack/react-router'
import byteSize from 'byte-size'

import { Badge } from '@/components/ui/Badge.tsx'
import { buttonVariants } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { Item, ItemActions, ItemContent, ItemGroup } from '@/components/ui/Item'
import { SegmentedProgressBar } from '@/components/ui/Progress'
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/Table'
import Actions from '@/components/ui/Table/Actions.tsx'
import { StatLabel } from '@/components/ui/Typography'

interface Props {
    storages: NodeStorage[]
}

const fmt = (bytes: number) => {
    const { value, unit } = byteSize(bytes, { units: 'iec', precision: 2 })

    return `${value} ${unit}`
}

const StorageName = ({ storage }: { storage: NodeStorage }) => (
    <Link
        className={cn(
            buttonVariants({ variant: 'link' }),
            'h-auto max-w-full min-w-0 justify-start self-start p-0 font-semibold'
        )}
        to='/admin/storage/$storageId'
        params={{ storageId: String(storage.id) }}
    >
        <span className='truncate'>{storage.displayName ?? storage.name}</span>
    </Link>
)

/**
 * The sentence under the bar, which changes with the backend because the same
 * arithmetic means different things.
 *
 * On a thin or deduplicating store the ledger exceeding the disk is ordinary, so
 * the line explains why there is no breakdown. On a thick one the gap is space
 * nobody can account for, which is worth naming. Returns null when there is
 * nothing true left to say -- printing "0 B committed" is worse than silence.
 */
const qualifier = (
    storage: NodeStorage,
    view: StorageCapacityView
): string | null => {
    if (view.isThin) {
        const why =
            storage.pveType === 'pbs'
                ? 'deduplicated on the server'
                : 'thin, so more may be promised than written'

        return view.committed > 0
            ? `${fmt(view.committed)} committed — ${why}`
            : why.charAt(0).toUpperCase() + why.slice(1)
    }

    if (view.committed > view.used) {
        return `${fmt(view.committed)} committed — more than is written to disk`
    }

    if (view.untracked) {
        return `${fmt(view.untracked)} untracked — on disk, but not Convoy's`
    }

    return view.committed > 0 ? `${fmt(view.committed)} committed` : null
}

/**
 * Who else is on this pool, in words.
 *
 * A "shared" badge says a pool is shared without saying what that costs the
 * reader: 20 TiB of free Ceph on four nodes is 20 TiB in total, not per node,
 * and an operator who does not know that will plan the same disk four times.
 */
const SharedWith = ({ storage }: { storage: NodeStorage }) =>
    storage.sharedWith.length > 0 ? (
        <StatLabel className='mt-1 block text-xs'>
            {storage.pveShared === false
                ? // One definition, N physically separate disks: the other
                  // nodes' figures are their own, so the warning would be
                  // exactly backwards here.
                  `Also on ${storage.sharedWith.map(node => node.name).join(', ')} — separate disks, this node's figures are its own`
                : `Shared with ${storage.sharedWith.map(node => node.name).join(', ')} — this capacity is not this node's alone`}
        </StatLabel>
    ) : null

/**
 * How full a storage is, and the one sentence that qualifies the number.
 *
 * A store Proxmox could not read shows no bar at all: it reports zeroes when an
 * export is unmounted, and a 0% meter reads as "plenty of room" on exactly the
 * store that is unavailable.
 */
const Capacity = ({ storage }: { storage: NodeStorage }) => {
    const view = storageCapacity(storage)

    if (!view.known) {
        return (
            <>
                <Badge variant='outline'>Unreadable</Badge>
                <StatLabel className='mt-1 block text-xs'>
                    Proxmox could not read it — offline or not mounted
                </StatLabel>
                <SharedWith storage={storage} />
            </>
        )
    }

    return (
        <>
            <div className='font-mono text-xs tabular-nums'>
                {view.percent.toFixed(0)}% · {fmt(view.used)} /{' '}
                {fmt(view.total)}
                {view.freeForConvoy !== null && (
                    <>
                        {' · '}
                        <span className='font-semibold'>
                            {fmt(view.freeForConvoy)}
                        </span>{' '}
                        free
                    </>
                )}
            </div>
            <SegmentedProgressBar
                className='mt-1.5 h-2'
                segments={view.segments}
            />
            {qualifier(storage, view) && (
                <StatLabel className='mt-1 block text-xs'>
                    {qualifier(storage, view)}
                </StatLabel>
            )}
            <SharedWith storage={storage} />
        </>
    )
}

const StorageList = ({ storages }: Props) => {
    const openModal = useOpenModal(useStoragesModalStore)

    const menu = (storage: NodeStorage) => (
        <>
            <DropdownMenuItem onClick={() => openModal('edit', storage)}>
                Edit
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem
                variant='destructive'
                onClick={() => openModal('delete', storage)}
            >
                Delete
            </DropdownMenuItem>
        </>
    )

    /*
     * Fullest first, unreadable last. The default order was insertion order,
     * which put whichever storage happened to be added most recently at the top
     * -- and floated the one storage with no figures above every real one.
     */
    const ordered = [...storages].sort((a, b) => {
        const left = storageCapacity(a)
        const right = storageCapacity(b)

        if (left.known !== right.known) return left.known ? -1 : 1

        return right.percent - left.percent
    })

    return (
        <Card>
            <CardContent variant={'flush'} className={'overflow-hidden'}>
                {/* Desktop: what it is on the left, how full it is on the right. */}
                <div className='hidden @3xl:block'>
                    <Table>
                        <TableHeader>
                            <TableRow className='hover:bg-transparent'>
                                <TableHead className='pl-4'>Storage</TableHead>
                                <TableHead className='w-[22rem]'>
                                    Capacity
                                </TableHead>
                                <TableHead className='w-12 pr-4' />
                            </TableRow>
                        </TableHeader>
                        <TableBody className='[&_tr:last-child]:border-0'>
                            {ordered.map(storage => (
                                <TableRow key={storage.id}>
                                    <TableCell className='max-w-0 py-3 pl-4 align-top'>
                                        <StorageName storage={storage} />
                                        <StorageSummary
                                            storage={storage}
                                            className='mt-0.5'
                                        />
                                    </TableCell>
                                    <TableCell className='py-3 align-top'>
                                        <Capacity storage={storage} />
                                    </TableCell>
                                    <TableCell className='py-3 pr-4 align-top'>
                                        <Actions>{menu(storage)}</Actions>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>

                {/* Narrow: the same two blocks stacked, as a divided list. */}
                <ItemGroup className='@3xl:hidden'>
                    {ordered.map(storage => (
                        <Item
                            key={storage.id}
                            size='sm'
                            className='border-b-border rounded-none last:border-b-transparent'
                        >
                            <ItemContent className='min-w-0 gap-1'>
                                <StorageName storage={storage} />
                                <StorageSummary storage={storage} />
                                <div className='mt-1 w-full'>
                                    <Capacity storage={storage} />
                                </div>
                            </ItemContent>
                            <ItemActions>
                                <Actions>{menu(storage)}</Actions>
                            </ItemActions>
                        </Item>
                    ))}
                </ItemGroup>
            </CardContent>
        </Card>
    )
}

export default StorageList

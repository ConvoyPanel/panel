import {
    type StorageDevice,
    describeBacking,
    deviceKind,
    deviceName,
    deviceOptions,
    deviceTitle,
    formatBytes,
} from '@/features/servers/storage/api.ts'
import { cn } from '@/utils'
import { useSortable } from '@dnd-kit/sortable'
import { CSS } from '@dnd-kit/utilities'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconDots, IconGripVertical } from '@tabler/icons-react'
import type { ReactNode } from 'react'

import { dragGrip } from '@/lib/drag-grip.ts'

import { Button } from '@/components/ui/Button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'
import { Switch } from '@/components/ui/Switch'
import { TableCell, TableRow } from '@/components/ui/Table'

interface CellProps {
    device: StorageDevice
    /** 1-based position in the boot order, or null when the device is skipped. */
    rank: number | null
    isMutating: boolean
    onToggleBoot: (boots: boolean) => void
    /** One place up or down the boot order; absent at that end of it. */
    onMoveUp?: () => void
    onMoveDown?: () => void
    /** Says more about it than its options do: how long a mounted ISO starts first. */
    note?: string
    /** What can be done with it: Eject for a mounted ISO. */
    action?: ReactNode
    /** The grip, wired for the row in the table and inert for the floating copy. */
    handle: ReactNode
}

const DeviceCells = ({
    device,
    rank,
    isMutating,
    onToggleBoot,
    onMoveUp,
    onMoveDown,
    note,
    action,
    handle,
}: CellProps) => {
    const { t } = useLingui()
    const name = deviceName(device)
    const kind = deviceKind(device)
    const backing = describeBacking(device)
    const options = note ?? deviceOptions(device).join(' · ')
    const size = device.size > 0 ? formatBytes(device.size) : null

    return (
        <>
            <TableCell className={'w-9 pl-4'}>{handle}</TableCell>

            <TableCell className={'w-8 tabular-nums max-sm:hidden'}>
                {/* Blank rather than a dash: the switch beside it already says
                    the device has no place in the order, and a column of
                    dashes reads as a rank of its own. Kept for screen readers,
                    which have no switch in view to infer it from. */}
                {rank ?? (
                    <span className={'sr-only'}>
                        <Trans>Not tried at boot</Trans>
                    </span>
                )}
            </TableCell>

            <TableCell className={'w-12'}>
                <Switch
                    checked={rank !== null}
                    disabled={isMutating}
                    onCheckedChange={onToggleBoot}
                    aria-label={
                        rank !== null
                            ? t`Stop booting from ${name}`
                            : t`Boot from ${name}`
                    }
                />
            </TableCell>

            <TableCell className={'w-60 max-w-60 max-sm:w-full max-sm:max-w-0'}>
                <span className={'flex min-w-0 flex-col'}>
                    <span
                        className={'truncate text-sm font-medium'}
                        title={name}
                    >
                        <span className={'max-sm:hidden'}>
                            {deviceTitle(device)}
                        </span>
                        <span className={'sm:hidden'}>{name}</span>
                    </span>
                    {/* On a phone the other columns fold into this line. */}
                    <span
                        className={
                            'text-hint text-muted-foreground text-pretty sm:hidden'
                        }
                    >
                        {kind === 'cloudinit'
                            ? backing
                            : kind === 'cdrom'
                              ? (note ?? size ?? t`Empty`)
                              : options}
                    </span>
                </span>
            </TableCell>

            <TableCell
                className={
                    'text-muted-foreground max-w-0 truncate font-mono max-sm:hidden'
                }
                title={backing ?? undefined}
            >
                {kind === 'cloudinit' ? (
                    <span className={'font-sans'}>{backing}</span>
                ) : (
                    (backing ?? (
                        <span className={'font-sans'}>
                            <Trans>Empty</Trans>
                        </span>
                    ))
                )}
            </TableCell>

            <TableCell
                className={
                    'w-24 text-right whitespace-nowrap tabular-nums max-sm:hidden'
                }
            >
                {size ?? '—'}
            </TableCell>

            {/* One muted, truncating line rather than a row of badges: it's
                the least important column, and chips made the disk rows taller
                than everything else. */}
            <TableCell
                className={'text-muted-foreground w-56 truncate max-sm:hidden'}
                title={options || undefined}
            >
                {options}
            </TableCell>

            <TableCell className={'w-20 pr-3 text-right'}>
                {/* Dragging is all there is to it with a mouse or a keyboard.
                    A finger gets the menu as well. */}
                {action ??
                    ((onMoveUp || onMoveDown) && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant={'ghost'}
                                    size={'icon'}
                                    className={'pointer-fine:hidden'}
                                    aria-label={t`Actions for ${name}`}
                                >
                                    <IconDots className={'size-4'} />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align={'end'}>
                                <DropdownMenuItem
                                    disabled={!onMoveUp || isMutating}
                                    onClick={onMoveUp}
                                >
                                    <Trans>Move up</Trans>
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    disabled={!onMoveDown || isMutating}
                                    onClick={onMoveDown}
                                >
                                    <Trans>Move down</Trans>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    ))}
            </TableCell>
        </>
    )
}

/** Lets the card find the row it is about to lift a copy out of, to measure it. */
export const deviceRowId = (interfaceName: string) =>
    `device-row-${interfaceName}`

type Props = Omit<CellProps, 'handle'>

/**
 * One attached device, and whether the firmware tries it.
 *
 * Boot participation is a switch on the device rather than membership of a
 * second list: a device the server has but does not boot from is still a device
 * the server has, and hiding it behind an "add" menu made removing it from the
 * order look like deleting the disk.
 */
const DeviceRow = ({ device, rank, ...cells }: Props) => {
    const { t } = useLingui()
    const name = deviceName(device)
    const {
        attributes,
        listeners,
        setNodeRef,
        transform,
        transition,
        isDragging,
    } = useSortable({
        id: device.interface,
        disabled: rank === null,
        // The row is already where it was dropped by the time the pointer is
        // released. dnd-kit's default is to FLIP it there anyway -- inverse
        // transforms on every row it displaced, animated to zero -- which
        // replays the move after the fact. This list happens to land on
        // dnd-kit's own bail-out for that, but only by how its ids resolve;
        // saying so outright keeps it from coming back.
        animateLayoutChanges: () => false,
    })

    return (
        <TableRow
            ref={setNodeRef}
            id={deviceRowId(device.interface)}
            // Translate, not Transform: the sortable strategy only ever moves
            // rows, so the scale half of the transform is a no-op that rides
            // along on every row's inline style for the length of the drag.
            style={{ transform: CSS.Translate.toString(transform), transition }}
            className={cn(
                'text-xs',
                // The floating copy is the one being moved, so this is the hole
                // it came out of — kept in place and dimmed so the row it will
                // drop back into stays legible.
                isDragging && 'opacity-40',
                // A device outside the boot order is still real hardware, so it
                // stays legible — just visibly not part of the sequence above.
                rank === null && 'text-muted-foreground'
            )}
        >
            <DeviceCells
                device={device}
                rank={rank}
                {...cells}
                handle={
                    // Only the devices that boot have an order to drag within,
                    // and listeners live on the handle rather than the row so
                    // the switch stays clickable.
                    rank !== null && (
                        <button
                            type={'button'}
                            className={dragGrip}
                            aria-label={t`Reorder ${name}`}
                            {...attributes}
                            {...listeners}
                        >
                            <IconGripVertical className={'size-4'} />
                        </button>
                    )
                }
            />
        </TableRow>
    )
}

/**
 * The copy that follows the pointer.
 *
 * It carries no sortable registration -- the row it was lifted out of still
 * holds that -- so it is free to go anywhere on the page while the list below
 * keeps sorting itself.
 */
export const DeviceRowOverlay = ({ device, rank, ...cells }: Props) => (
    <TableRow
        // Chrome lives on the table around it -- a bare `tr` paints a
        // background unevenly and drops a ring outright. Hover is off because
        // the pointer is by definition on top of this one.
        className={'text-xs hover:bg-transparent [&>td]:border-0'}
    >
        <DeviceCells
            device={device}
            rank={rank}
            {...cells}
            handle={
                <span className={cn(dragGrip, 'cursor-grabbing')}>
                    <IconGripVertical className={'size-4'} />
                </span>
            }
        />
    </TableRow>
)

export default DeviceRow

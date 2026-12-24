import {
    StorageFree,
    StorageName,
    StorageType,
    StorageUsage,
    byFullness,
    formatBytes,
    freeBytes,
    storageTitle,
    usedShare,
} from '@/features/nodes/components/Storages/StorageCells.tsx'
import useStoragesModalStore from '@/features/nodes/hooks/use-storages-modal-store.ts'
import {
    backendLabel,
    storageCapacity,
} from '@/features/nodes/storages/capacity.ts'
import { NodeStorage } from '@/features/nodes/types.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import useUrlSort from '@/hooks/use-url-sort.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useParams } from '@tanstack/react-router'

import { Card } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import Actions from '@/components/ui/Table/Actions.tsx'

interface Props {
    /** Undefined while they load. */
    storages: NodeStorage[] | undefined
}

/**
 * What Convoy has promised on the store: server disks, backups and ISOs at
 * their provisioned sizes. On a thin store it can pass what is written, which
 * is ordinary there and the reason it is a column of its own.
 */
const Committed = ({ storage }: { storage: NodeStorage }) => {
    const { committed } = storageCapacity(storage)

    return committed > 0 ? (
        <span className={'tabular-nums'}>{formatBytes(committed)}</span>
    ) : (
        <span className={'text-faint'}>
            <Trans>None</Trans>
        </span>
    )
}

/** A node's storages, fullest first, unreadable last. */
const StorageList = ({ storages }: Props) => {
    const { t } = useLingui()
    const { nodeId } = useParams({ strict: false })
    const { sorting, setSorting } = useUrlSort()
    const openModal = useOpenModal(useStoragesModalStore)

    const columns: CardTableColumn<NodeStorage>[] = [
        {
            key: 'name',
            sortBy: storageTitle,
            header: t`Name`,
            cell: storage => (
                <StorageName storage={storage} nodeId={Number(nodeId)} />
            ),
        },
        {
            key: 'id',
            phone: 'hide',
            sortBy: storage => storage.name,
            header: t`Proxmox ID`,
            className:
                'text-muted-foreground hidden whitespace-nowrap @3xl:table-cell',
            headerClassName: 'hidden @3xl:table-cell',
            cell: storage => storage.name,
        },
        {
            key: 'type',
            phone: 'hide',
            sortBy: storage => backendLabel(storage.pveType),
            header: t`Type`,
            fill: true,
            className: 'text-muted-foreground hidden @2xl:table-cell',
            headerClassName: 'hidden @2xl:table-cell',
            cell: storage => <StorageType storage={storage} />,
        },
        {
            key: 'usage',
            sortBy: usedShare,
            header: t`Used`,
            className: 'hidden @xl:table-cell',
            headerClassName: 'hidden @xl:table-cell',
            cell: storage => <StorageUsage storage={storage} />,
        },
        {
            key: 'free',
            phone: 'labeled',
            sortBy: freeBytes,
            header: t`Free`,
            align: 'right',
            className: 'whitespace-nowrap',
            cell: storage => <StorageFree storage={storage} />,
        },
        {
            key: 'committed',
            phone: 'hide',
            sortBy: storage => storageCapacity(storage).committed,
            header: t`Committed`,
            align: 'right',
            className: 'hidden whitespace-nowrap @3xl:table-cell',
            headerClassName: 'hidden @3xl:table-cell',
            cell: storage => <Committed storage={storage} />,
        },
        {
            key: 'actions',
            align: 'right',
            cell: storage => (
                <Actions>
                    <DropdownMenuItem
                        onClick={() => openModal('edit', storage)}
                    >
                        <Trans>Edit</Trans>
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => openModal('delete', storage)}
                    >
                        <Trans>Delete</Trans>
                    </DropdownMenuItem>
                </Actions>
            ),
        },
    ]

    return (
        <Card>
            <CardTable
                stackOnPhone
                caption={t`Storages on this node`}
                rows={storages && [...storages].sort(byFullness)}
                rowKey={storage => storage.id}
                columns={columns}
                sorting={sorting}
                setSorting={setSorting}
            />
        </Card>
    )
}

export default StorageList

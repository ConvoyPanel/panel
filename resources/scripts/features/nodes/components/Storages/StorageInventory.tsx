import {
    AllocatedLabel,
    StorageAllocated,
    StorageFree,
    StorageName,
    StorageType,
    StorageUsage,
    allocatedBytes,
    byFullness,
    freeBytes,
    storageTitle,
    usedShare,
} from '@/features/nodes/components/Storages/StorageCells.tsx'
import { backendLabel } from '@/features/nodes/storages/capacity.ts'
import { NodeStorage } from '@/features/nodes/types.ts'
import useUrlSort from '@/hooks/use-url-sort.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

import { Card } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'

interface Props {
    /** Undefined while they load. */
    storages: NodeStorage[] | undefined
}

/**
 * Which hosts reach this storage, each linked to that node's Storages tab,
 * where the storage can be changed. Never cut to a count: it is what tells one
 * pool mounted by four hosts from four disks that share the name `local-lvm`.
 */
const Nodes = ({ storage }: { storage: NodeStorage }) =>
    storage.sharedWith.length > 0 ? (
        <span className={'flex flex-wrap gap-x-1.5'}>
            {storage.sharedWith.map((node, index) => (
                <span key={node.id}>
                    <Link
                        className={
                            'text-foreground underline-offset-4 hover:underline'
                        }
                        to={'/admin/nodes/$nodeId/storages'}
                        params={{ nodeId: String(node.id) }}
                    >
                        {node.name}
                    </Link>
                    {index < storage.sharedWith.length - 1 && ','}
                </span>
            ))}
        </span>
    ) : (
        <span className={'text-faint'}>
            <Trans>None</Trans>
        </span>
    )

const columns: CardTableColumn<NodeStorage>[] = [
    {
        key: 'name',
        sortBy: storageTitle,
        header: <Trans>Name</Trans>,
        cell: storage => <StorageName storage={storage} />,
    },
    {
        key: 'id',
        phone: 'hide',
        sortBy: storage => storage.name,
        header: <Trans>Proxmox ID</Trans>,
        className:
            'text-muted-foreground hidden whitespace-nowrap @3xl:table-cell',
        headerClassName: 'hidden @3xl:table-cell',
        cell: storage => storage.name,
    },
    {
        key: 'type',
        phone: 'hide',
        sortBy: storage => backendLabel(storage.pveType),
        header: <Trans>Type</Trans>,
        className: 'text-muted-foreground hidden @2xl:table-cell',
        headerClassName: 'hidden @2xl:table-cell',
        cell: storage => <StorageType storage={storage} />,
    },
    {
        key: 'nodes',
        sortBy: storage => storage.sharedWith.map(node => node.name).join(),
        header: <Trans>Nodes</Trans>,
        fill: true,
        className: 'hidden @3xl:table-cell',
        headerClassName: 'hidden @3xl:table-cell',
        cell: storage => <Nodes storage={storage} />,
    },
    {
        key: 'usage',
        sortBy: usedShare,
        header: <Trans>Used</Trans>,
        className: 'hidden @xl:table-cell',
        headerClassName: 'hidden @xl:table-cell',
        cell: storage => <StorageUsage storage={storage} />,
    },
    {
        key: 'free',
        phone: 'labeled',
        sortBy: freeBytes,
        header: <Trans>Free</Trans>,
        align: 'right',
        className: 'whitespace-nowrap',
        cell: storage => <StorageFree storage={storage} />,
    },
    {
        key: 'allocated',
        sortBy: allocatedBytes,
        header: <AllocatedLabel />,
        align: 'right',
        className: 'hidden whitespace-nowrap @3xl:table-cell',
        headerClassName: 'hidden @3xl:table-cell',
        cell: storage => <StorageAllocated storage={storage} />,
    },
]

/**
 * Every storage across every node, fullest first, unreadable last: the same
 * order a node's own list uses, so moving between the two does not reshuffle
 * what the reader was looking at.
 */
const StorageInventory = ({ storages }: Props) => {
    const { t } = useLingui()
    const { sorting, setSorting } = useUrlSort()

    return (
        <Card>
            <CardTable
                stackOnPhone
                caption={t`Storages across all nodes`}
                rows={storages && [...storages].sort(byFullness)}
                rowKey={storage => storage.id}
                columns={columns}
                sorting={sorting}
                setSorting={setSorting}
            />
        </Card>
    )
}

export default StorageInventory

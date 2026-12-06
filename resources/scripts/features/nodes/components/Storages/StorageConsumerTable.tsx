import { formatBytes } from '@/features/nodes/components/Storages/StorageCells.tsx'
import type { StorageConsumer } from '@/features/nodes/storages/api.ts'

import { Card } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import Actions from '@/components/ui/Table/Actions.tsx'

interface Props {
    /** The tray's title, in the first column's place: Servers, Backups. */
    title: string
    rows: StorageConsumer[]
    /** What the second column holds: an owner, a server. */
    ownerLabel?: string
    /** Absent when this kind cannot be removed from here. */
    onDelete?: (row: StorageConsumer) => void
}

/**
 * One kind of thing occupying a storage: what it is, how much room it takes,
 * and whether it can be removed. Rows arrive largest first from the API, so
 * the order does not depend on which screen asked.
 */
const StorageConsumerTable = ({ title, rows, ownerLabel, onDelete }: Props) => {
    const columns: CardTableColumn<StorageConsumer>[] = [
        {
            key: 'name',
            className: 'whitespace-nowrap',
            cell: row => (
                <span className={'text-foreground font-medium'}>
                    {row.name}
                </span>
            ),
        },
        {
            key: 'detail',
            header: 'Detail',
            className:
                'text-muted-foreground hidden whitespace-nowrap @xl:table-cell',
            headerClassName: 'hidden @xl:table-cell',
            // The API writes `vmid 104`.
            cell: row => row.detail?.replace(/^vmid\b/, 'VMID'),
        },
        ...(ownerLabel
            ? [
                  {
                      key: 'owner',
                      header: ownerLabel,
                      fill: true,
                      className:
                          'text-muted-foreground hidden @2xl:table-cell',
                      headerClassName: 'hidden @2xl:table-cell',
                      cell: (row: StorageConsumer) => row.owner,
                  },
              ]
            : []),
        {
            key: 'size',
            header: 'Size',
            align: 'right',
            className: 'whitespace-nowrap tabular-nums',
            cell: row => formatBytes(row.size),
        },
        ...(onDelete
            ? [
                  {
                      key: 'actions',
                      align: 'right' as const,
                      cell: (row: StorageConsumer) => (
                          // A locked row says why instead of opening onto
                          // nothing.
                          <Actions
                              disabledReason={
                                  row.deletable ? undefined : 'Locked'
                              }
                          >
                              <DropdownMenuItem
                                  variant={'destructive'}
                                  onClick={() => onDelete(row)}
                              >
                                  Delete
                              </DropdownMenuItem>
                          </Actions>
                      ),
                  },
              ]
            : []),
    ]

    return (
        <Card>
            <CardTable
                title={title}
                caption={`${title} on this storage`}
                rows={rows}
                rowKey={row => row.id}
                columns={columns}
                empty={<span className={'text-muted-foreground'}>None</span>}
            />
        </Card>
    )
}

export default StorageConsumerTable

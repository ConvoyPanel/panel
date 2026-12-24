import { formatBytes } from '@/features/nodes/components/Storages/StorageCells.tsx'
import type { StorageConsumer } from '@/features/nodes/storages/api.ts'
import useUrlSort from '@/hooks/use-url-sort.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Card } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import Actions from '@/components/ui/Table/Actions.tsx'

interface Props {
    /** The tray's title, in the first column's place: Servers, Backups. */
    title: string
    /** The table's accessible name. */
    caption: string
    rows: StorageConsumer[]
    /** The search param its sort is kept in. */
    sortKey: string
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
const StorageConsumerTable = ({
    title,
    caption,
    rows,
    sortKey,
    ownerLabel,
    onDelete,
}: Props) => {
    const { t } = useLingui()
    const { sorting, setSorting } = useUrlSort(sortKey)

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
            sortBy: row => row.detail,
            header: t`Detail`,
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
                      sortBy: (row: StorageConsumer) => row.owner,
                      header: ownerLabel,
                      fill: true,
                      className: 'text-muted-foreground hidden @2xl:table-cell',
                      headerClassName: 'hidden @2xl:table-cell',
                      cell: (row: StorageConsumer) => row.owner,
                  },
              ]
            : []),
        {
            key: 'size',
            sortBy: row => row.size,
            header: t`Size`,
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
                          // A row that can't be deleted says why instead of
                          // opening onto nothing. A backup has no detail, its
                          // age, until it has finished.
                          <Actions
                              // The API asks for this for servers and for backups.
                              permission='servers.manage'
                              disabledReason={
                                  row.deletable
                                      ? undefined
                                      : row.detail === null
                                        ? t`Still running`
                                        : t`Locked`
                              }
                          >
                              <DropdownMenuItem
                                  variant={'destructive'}
                                  onClick={() => onDelete(row)}
                              >
                                  <Trans>Delete</Trans>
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
                caption={caption}
                rows={rows}
                rowKey={row => row.id}
                columns={columns}
                sorting={sorting}
                setSorting={setSorting}
                empty={
                    <span className={'text-muted-foreground'}>
                        <Trans>None</Trans>
                    </span>
                }
            />
        </Card>
    )
}

export default StorageConsumerTable

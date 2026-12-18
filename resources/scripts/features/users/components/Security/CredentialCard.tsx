import { Key, ReactNode } from 'react'

import { TablerIcon } from '@/lib/tabler.ts'

import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import Actions from '@/components/ui/Table/Actions.tsx'

/** The credential's mark: its glyph on a neutral tile, like the node glyph. */
export const CredentialGlyph = ({ icon: Icon }: { icon: TablerIcon }) => (
    <span
        aria-hidden
        className={
            'bg-hover text-muted-foreground grid size-6 shrink-0 place-items-center rounded-[5px]'
        }
    >
        <Icon className={'size-4'} stroke={1.75} />
    </span>
)

interface Props<T> {
    /** Names what the rows are, in the tray's title row. */
    title: string
    /**
     * Column labels instead of the title row, for a page whose heading
     * already names the list: the first labels the name, the rest the
     * details in order. A tray gets one or the other, never both.
     */
    labels?: string[]
    icon: TablerIcon
    isLoading: boolean
    isError: boolean
    onRetry: () => void
    emptyTitle: string
    items: T[] | undefined
    rowKey: (item: T) => Key
    name: (item: T) => ReactNode
    /**
     * The facts after the name, each its own muted column on a wide screen
     * and folded under the name on a phone.
     */
    details: ((item: T) => ReactNode)[]
    /**
     * The one destructive action, last in the row's menu. Left out when the
     * admin can't change this account, and the menu goes with it.
     */
    revokeLabel: string
    onRevoke?: (item: T) => void
    /** One action on the whole list, in the title row. */
    action?: ReactNode
}

/**
 * The shell every credential list on a user's Security page shares: the
 * title row, then one 48px row per credential in the white card, each with
 * its glyph, name, facts and a ⋯ menu (the account's own security page uses
 * the same rows). An admin can take a credential away but not add one, so
 * the menu holds the revoke alone.
 */
const CredentialCard = <T,>({
    title,
    labels,
    icon,
    isLoading,
    isError,
    onRetry,
    emptyTitle,
    items,
    rowKey,
    name,
    details,
    revokeLabel,
    onRevoke,
    action,
}: Props<T>) => {
    const columns: CardTableColumn<T>[] = [
        {
            key: 'name',
            header: labels?.[0],
            fill: true,
            // `max-w-0` lets the name truncate instead of widening the table.
            className: 'max-w-0',
            cell: item => (
                <span className={'flex min-w-0 items-center gap-3'}>
                    <CredentialGlyph icon={icon} />
                    <span className={'flex min-w-0 flex-col'}>
                        <span
                            className={'text-foreground truncate font-medium'}
                        >
                            {name(item)}
                        </span>
                        <span
                            className={
                                'text-hint text-muted-foreground flex min-w-0 flex-wrap gap-x-2 sm:hidden'
                            }
                        >
                            {details.map((detail, index) => (
                                <span key={index}>{detail(item)}</span>
                            ))}
                        </span>
                    </span>
                </span>
            ),
        },
        ...details.map(
            (detail, index): CardTableColumn<T> => ({
                key: `detail-${index}`,
                header: labels?.[index + 1],
                headerClassName: 'max-sm:hidden',
                className:
                    'text-muted-foreground whitespace-nowrap tabular-nums max-sm:hidden',
                cell: detail,
            })
        ),
        ...(onRevoke
            ? [
                  {
                      key: 'actions',
                      cell: (item: T) => (
                          <Actions>
                              <DropdownMenuItem
                                  variant={'destructive'}
                                  onClick={() => onRevoke(item)}
                              >
                                  {revokeLabel}
                              </DropdownMenuItem>
                          </Actions>
                      ),
                  },
              ]
            : []),
    ]

    return (
        <Card>
            {!labels && (
                <CardHeader>
                    <CardTitle>{title}</CardTitle>
                    {action && <CardAction>{action}</CardAction>}
                </CardHeader>
            )}
            {isError && !items ? (
                <CardContent>
                    <CollectionErrorState onRetry={onRetry} />
                </CardContent>
            ) : isLoading || !items ? (
                <CardContent variant={'rows'}>
                    <CardRow className={'min-h-12'}>
                        <Skeleton className={'h-5 w-full'} />
                    </CardRow>
                </CardContent>
            ) : (
                <CardTable
                    caption={title}
                    rows={items}
                    rowKey={rowKey}
                    columns={columns}
                    empty={
                        <SimpleEmptyState
                            illustration={'none'}
                            icon={icon}
                            title={emptyTitle}
                        />
                    }
                />
            )}
        </Card>
    )
}

export default CredentialCard

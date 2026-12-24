import { useWebhooks } from '@/features/webhooks/api.ts'
import DeliveryStatusBadge from '@/features/webhooks/components/DeliveryStatusBadge.tsx'
import WebhookFormDialog from '@/features/webhooks/components/WebhookFormDialog.tsx'
import WebhookSecretDialog from '@/features/webhooks/components/WebhookSecret.tsx'
import WebhookState from '@/features/webhooks/components/WebhookState.tsx'
import useWebhookActions from '@/features/webhooks/hooks/use-webhook-actions.ts'
import { type Webhook, summarizeEvents } from '@/features/webhooks/types.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { formatDistanceToNow } from 'date-fns'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import { Heading } from '@/components/ui/Typography'

const LatestDelivery = ({ webhook }: { webhook: Webhook }) => {
    const delivery = webhook.latestDelivery

    if (!delivery) {
        return (
            <span className={'text-faint'}>
                <Trans>None</Trans>
            </span>
        )
    }

    return (
        <span className={'flex items-center gap-2 whitespace-nowrap'}>
            <DeliveryStatusBadge delivery={delivery} />
            <span className={'text-muted-foreground'}>
                {formatDistanceToNow(new Date(delivery.createdAt), {
                    addSuffix: true,
                })}
            </span>
        </span>
    )
}

/** How much of a URL's end always shows. */
const URL_TAIL = 14

const WebhookLink = ({ webhook }: { webhook: Webhook }) => (
    <Link
        className={
            'text-foreground flex max-w-[24rem] font-medium underline-offset-4 hover:underline'
        }
        to={'/admin/webhooks/$webhookUuid'}
        params={{ webhookUuid: webhook.uuid }}
        title={webhook.url}
    >
        {/* Cut in the middle: a dozen webhooks on one host differ only at
            the end. */}
        <span className={'truncate'}>{webhook.url.slice(0, -URL_TAIL)}</span>
        <span className={'shrink-0 whitespace-pre'}>
            {webhook.url.slice(-URL_TAIL)}
        </span>
    </Link>
)

const WebhooksIndex = () => {
    const { t } = useLingui()
    const [editing, setEditing] = useState<Webhook | 'new' | null>(null)
    const { queryParams, tableProps } = useDataTable()
    const { data, isPlaceholderData, isError, refetch } =
        useWebhooks(queryParams)
    const { sendTest, confirmRotate, confirmDelete, secret, clearSecret } =
        useWebhookActions()

    const renderActions = (webhook: Webhook) => (
        <>
            <DropdownMenuItem asChild>
                <Link
                    to={'/admin/webhooks/$webhookUuid'}
                    params={{ webhookUuid: webhook.uuid }}
                >
                    <Trans>Deliveries</Trans>
                </Link>
            </DropdownMenuItem>
            <DropdownMenuItem onClick={() => setEditing(webhook)}>
                <Trans>Edit</Trans>
            </DropdownMenuItem>
            <DropdownMenuItem onClick={() => sendTest(webhook)}>
                <Trans>Send test</Trans>
            </DropdownMenuItem>
            <DropdownMenuItem onClick={() => confirmRotate(webhook)}>
                <Trans>Rotate secret</Trans>
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem
                variant={'destructive'}
                onClick={() => confirmDelete(webhook)}
            >
                <Trans>Delete</Trans>
            </DropdownMenuItem>
        </>
    )

    const columns: ColumnDef<Webhook>[] = [
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title='URL' />
            ),
            accessorKey: 'url',
            enableHiding: false,
            meta: { skeletonWidth: '14rem' },
            cell: ({ row }) => <WebhookLink webhook={row.original} />,
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Description`} />
            ),
            accessorKey: 'description',
            meta: { skeletonWidth: '10rem' },
            cell: ({ cell }) => (
                <span className={'text-muted-foreground'}>
                    {cell.getValue<string | null>()}
                </span>
            ),
        },
        {
            header: () => <Trans>Events</Trans>,
            id: 'events',
            meta: { skeletonWidth: '6rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground whitespace-nowrap'}>
                    {summarizeEvents(row.original.events)}
                </span>
            ),
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`State`} />
            ),
            accessorKey: 'isEnabled',
            size: 120,
            meta: { skeletonWidth: '4rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground'}>
                    <WebhookState webhook={row.original} />
                </span>
            ),
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t`Latest delivery`}
                />
            ),
            id: 'latestDelivery',
            accessorFn: webhook => webhook.latestDelivery?.createdAt,
            meta: { skeletonWidth: '8rem' },
            cell: ({ row }) => <LatestDelivery webhook={row.original} />,
        },
        actionsColumn<Webhook>(({ row }) => renderActions(row.original)),
    ]

    const addButton = (
        <Button onClick={() => setEditing('new')}>
            <IconPlus className={'size-4'} />
            <Trans>Add webhook</Trans>
        </Button>
    )

    // The dialogs stay mounted when the first webhook turns the empty state into
    // the table, or the new webhook's secret would be gone with the old dialog.
    return (
        <>
            {data && data.pagination.total === 0 ? (
                // No webhooks at all: the empty state is the page (Empty board).
                <SimpleEmptyState
                    page
                    illustration={'link'}
                    title={t`No webhooks`}
                    description={t`Add a webhook to send panel events to a URL.`}
                    action={addButton}
                />
            ) : (
                <>
                    <Heading>
                        <Trans>Webhooks</Trans>
                    </Heading>
                    <DataTable
                        data={data}
                        columns={columns}
                        paginated
                        toolbar
                        isPlaceholderData={isPlaceholderData}
                        isError={isError}
                        onRetry={refetch}
                        rightActions={addButton}
                        mobileRow={row => {
                            const webhook = row.original

                            return (
                                <div
                                    role={'listitem'}
                                    className={
                                        'flex items-center gap-3 py-3 pr-2 pl-4'
                                    }
                                >
                                    <div
                                        className={
                                            'flex min-w-0 flex-1 flex-col gap-1'
                                        }
                                    >
                                        <WebhookLink webhook={webhook} />
                                        {webhook.description && (
                                            <span
                                                className={
                                                    'text-hint text-muted-foreground truncate'
                                                }
                                            >
                                                {webhook.description}
                                            </span>
                                        )}
                                        <span
                                            className={
                                                'text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1'
                                            }
                                        >
                                            <WebhookState webhook={webhook} />
                                            <span>
                                                {summarizeEvents(
                                                    webhook.events
                                                )}
                                            </span>
                                            <LatestDelivery webhook={webhook} />
                                        </span>
                                    </div>
                                    <Actions>{renderActions(webhook)}</Actions>
                                </div>
                            )
                        }}
                        {...tableProps}
                    />
                </>
            )}
            <WebhookFormDialog
                target={editing}
                close={() => setEditing(null)}
            />
            <WebhookSecretDialog secret={secret} onClose={clearSecret} />
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/webhooks/')({
    component: WebhooksIndex,
})

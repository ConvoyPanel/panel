import {
    redeliverWebhookDelivery,
    useWebhook,
    useWebhookDeliveries,
    useWebhookEvents,
    webhookQueries,
} from '@/features/webhooks/api.ts'
import DeliveryDialog from '@/features/webhooks/components/DeliveryDialog.tsx'
import DeliveryStatusBadge from '@/features/webhooks/components/DeliveryStatusBadge.tsx'
import WebhookFormDialog from '@/features/webhooks/components/WebhookFormDialog.tsx'
import WebhookSecretDialog from '@/features/webhooks/components/WebhookSecret.tsx'
import useWebhookActions from '@/features/webhooks/hooks/use-webhook-actions.ts'
import {
    type WebhookDelivery,
    type WebhookDeliveryStatus,
    deliveryStatusLabels,
    entryMatches,
    summarizeEvents,
    webhookName,
} from '@/features/webhooks/types.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { msg } from '@lingui/core/macro'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { IconDots, IconSend } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute, useNavigate } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { format, formatDistanceToNow } from 'date-fns'
import { parseAsString, useQueryState } from 'nuqs'
import { useMemo, useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import DataTableFilteredEmpty from '@/components/ui/DataTable/DataTableFilteredEmpty.tsx'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { PageToolbar } from '@/components/ui/PageToolbar'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { StatusDot } from '@/components/ui/Status'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'
import { Heading } from '@/components/ui/Typography'

const ALL = 'all'

const STATUS_OPTIONS = [
    { value: ALL, label: msg`All` },
    ...(['succeeded', 'pending', 'failed'] as WebhookDeliveryStatus[]).map(
        status => ({ value: status, label: deliveryStatusLabels[status] })
    ),
]

/** A small dot between the facts on the identity line. */
const Dot = () => (
    <span aria-hidden className={'bg-placeholder size-[3px] rounded-full'} />
)

/** The test button's event, which a webhook gets whatever it subscribes to. */
const PING_EVENT = 'webhook.ping'

const DeliveryTime = ({ delivery }: { delivery: WebhookDelivery }) => (
    <span
        className={'whitespace-nowrap tabular-nums'}
        title={format(new Date(delivery.createdAt), 'PPpp')}
    >
        {formatDistanceToNow(new Date(delivery.createdAt), {
            addSuffix: true,
        })}
    </span>
)

/** The event name opens the delivery, like a name links to its page. */
const EventButton = ({
    delivery,
    onView,
}: {
    delivery: WebhookDelivery
    onView: (delivery: WebhookDelivery) => void
}) => (
    <button
        type={'button'}
        className={
            'text-foreground focus-visible:shadow-focus truncate rounded-sm text-left font-medium underline-offset-4 outline-none hover:underline'
        }
        onClick={() => onView(delivery)}
    >
        {delivery.event}
    </button>
)

const WebhookDetail = () => {
    const { t, i18n } = useLingui()
    const { webhookUuid } = Route.useParams()
    const navigate = useNavigate()
    const { data: webhook } = useWebhook(webhookUuid)
    const { data: catalog } = useWebhookEvents()

    const [editing, setEditing] = useState(false)
    const [viewing, setViewing] = useState<WebhookDelivery | null>(null)

    const [status, setStatus] = useQueryState(
        'status',
        parseAsString.withDefault(ALL)
    )
    const [event, setEvent] = useQueryState(
        'event',
        parseAsString.withDefault(ALL)
    )
    const filtered = status !== ALL || event !== ALL

    const { queryParams, tableProps } = useDataTable()
    const { data, isPlaceholderData, isError, refetch } = useWebhookDeliveries(
        webhookUuid,
        {
            page: queryParams.page,
            perPage: queryParams.perPage,
            filters: {
                status: status === ALL ? null : status,
                event: event === ALL ? null : event,
            },
            sorts: queryParams.sorts,
        }
    )

    const mutateWebhook = useQueryMutator(
        webhookQueries.detail(webhookUuid).queryKey
    )
    const mutateLists = useQueryMutator(webhookQueries.lists())

    const { sendTest, confirmRotate, confirmDelete, secret, clearSecret } =
        useWebhookActions({
            onDeleted: () => navigate({ to: '/admin/webhooks', replace: true }),
        })

    const { mutate: redeliver } = useMutation({
        mutationFn: (delivery: WebhookDelivery) =>
            redeliverWebhookDelivery(webhookUuid, delivery.uuid),
        onSuccess: updated => {
            toast.add({ title: t`Redelivery queued`, type: 'success' })
            setViewing(current =>
                current?.uuid === updated.uuid ? updated : current
            )
            void mutateWebhook()
            void mutateLists()
        },
        onError: e =>
            toast.add({
                title: t`Couldn't redeliver`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    // The events this webhook can have received, so the filter offers only
    // those rather than the whole catalog.
    const eventOptions = useMemo(() => {
        const subscribed = (catalog ?? []).filter(name =>
            webhook?.events.some(entry => entryMatches(entry, name))
        )

        return [
            { value: ALL, label: t`All events` },
            ...[PING_EVENT, ...subscribed].map(name => ({
                value: name,
                label: name,
            })),
        ]
    }, [catalog, webhook?.events, t])

    if (!webhook) {
        return (
            <>
                <div className={'flex flex-col gap-1.5'}>
                    <Skeleton className={'h-8 w-64'} />
                    <Skeleton className={'h-5 w-80'} />
                </div>
                <Skeleton className={'rounded-tray h-96 w-full'} />
            </>
        )
    }

    const changeFilter = (set: (value: string) => void) => (value: string) => {
        set(value)
        // A narrower filter can leave the current page past the last one.
        tableProps.setPage(1)
    }

    const clearFilters = () => {
        void setStatus(null)
        void setEvent(null)
        tableProps.setPage(1)
    }

    const renderActions = (delivery: WebhookDelivery) => (
        <>
            <DropdownMenuItem onClick={() => setViewing(delivery)}>
                <Trans>View</Trans>
            </DropdownMenuItem>
            <DropdownMenuItem
                disabled={delivery.status === 'pending'}
                onClick={() => redeliver(delivery)}
            >
                <Trans>Redeliver</Trans>
            </DropdownMenuItem>
        </>
    )

    const columns: ColumnDef<WebhookDelivery>[] = [
        {
            header: () => <Trans>Event</Trans>,
            accessorKey: 'event',
            enableHiding: false,
            meta: { skeletonWidth: '12rem' },
            cell: ({ row }) => (
                <EventButton delivery={row.original} onView={setViewing} />
            ),
        },
        {
            header: () => <Trans>Status</Trans>,
            accessorKey: 'status',
            size: 126,
            meta: { skeletonWidth: '5rem' },
            cell: ({ row }) => (
                <DeliveryStatusBadge status={row.original.status} />
            ),
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Response`} />
            ),
            accessorKey: 'responseStatus',
            meta: { skeletonWidth: '3rem' },
            cell: ({ cell }) => {
                const value = cell.getValue<number | null>()

                return value === null ? (
                    <span className={'text-faint'}>
                        <Trans>None</Trans>
                    </span>
                ) : (
                    <span className={'text-muted-foreground tabular-nums'}>
                        {value}
                    </span>
                )
            },
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Attempts`} />
            ),
            accessorKey: 'attempts',
            meta: { skeletonWidth: '2rem' },
            cell: ({ cell }) => (
                <span className={'text-muted-foreground tabular-nums'}>
                    {cell.getValue<number>()}
                </span>
            ),
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Time`} />
            ),
            accessorKey: 'createdAt',
            meta: { skeletonWidth: '6rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground'}>
                    <DeliveryTime delivery={row.original} />
                </span>
            ),
        },
        actionsColumn<WebhookDelivery>(({ row }) =>
            renderActions(row.original)
        ),
    ]

    const testButton = (
        <Button variant={'outline'} onClick={() => sendTest(webhook)}>
            <IconSend className={'size-4'} />
            <Trans>Send test</Trans>
        </Button>
    )

    return (
        <>
            {/* The name, then the identity line under it: the URL, whether
                it is on and what it listens to (Node board). */}
            <div className={'flex min-w-0 flex-col gap-1.5'}>
                <Heading className={'break-all'}>
                    <bdi>{webhookName(webhook)}</bdi>
                </Heading>
                <div
                    className={
                        'text-muted-foreground flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1'
                    }
                >
                    <StatusDot tone={webhook.isEnabled ? 'success' : 'neutral'}>
                        {webhook.isEnabled ? t`Enabled` : t`Disabled`}
                    </StatusDot>
                    {webhook.description && (
                        <>
                            <Dot />
                            <span className={'min-w-0 break-all'}>
                                {webhook.url}
                            </span>
                        </>
                    )}
                    <Dot />
                    <span>{summarizeEvents(webhook.events)}</span>
                </div>
            </div>

            <PageToolbar
                actions={
                    <>
                        {testButton}
                        <Button
                            variant={'outline'}
                            onClick={() => setEditing(true)}
                        >
                            <Trans>Edit</Trans>
                        </Button>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant={'ghost'}
                                    size={'icon'}
                                    aria-label={t`More actions`}
                                    className={
                                        'text-faint hover:text-foreground'
                                    }
                                >
                                    <IconDots className={'size-4'} />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align={'end'}>
                                <DropdownMenuItem
                                    onClick={() => confirmRotate(webhook)}
                                >
                                    <Trans>Rotate secret</Trans>
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    variant={'destructive'}
                                    onClick={() => confirmDelete(webhook)}
                                >
                                    <Trans>Delete</Trans>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </>
                }
            >
                <div
                    className={
                        'clip-slack no-scrollbar scroll-fade-x max-w-full shrink-0 overflow-x-auto'
                    }
                >
                    <SegmentedControl
                        value={status}
                        onValueChange={changeFilter(setStatus)}
                        aria-label={t`Status`}
                    >
                        {STATUS_OPTIONS.map(option => (
                            <SegmentedControlItem
                                key={option.value}
                                value={option.value}
                            >
                                {i18n._(option.label)}
                            </SegmentedControlItem>
                        ))}
                    </SegmentedControl>
                </div>
                <Select
                    value={event}
                    onValueChange={value =>
                        value && changeFilter(setEvent)(value)
                    }
                >
                    <SelectTrigger
                        className={'w-full sm:w-64'}
                        aria-label={t`Filter by event`}
                    >
                        <SelectValue>
                            {(value: string) =>
                                value === ALL ? t`All events` : value
                            }
                        </SelectValue>
                    </SelectTrigger>
                    <SelectContent>
                        {eventOptions.map(option => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </PageToolbar>

            <DataTable
                data={data}
                columns={columns}
                paginated
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                emptyState={
                    <Card>
                        <CardContent>
                            {filtered ? (
                                <DataTableFilteredEmpty
                                    onClear={clearFilters}
                                />
                            ) : (
                                <SimpleEmptyState
                                    illustration={'log'}
                                    title={t`No deliveries`}
                                    description={t`Send a test to check the URL answers.`}
                                />
                            )}
                        </CardContent>
                    </Card>
                }
                mobileRow={row => {
                    const delivery = row.original
                    const { attempts } = delivery

                    return (
                        <div
                            role={'listitem'}
                            className={'flex items-center gap-3 py-3 pr-2 pl-4'}
                        >
                            <div
                                className={'flex min-w-0 flex-1 flex-col gap-1'}
                            >
                                <EventButton
                                    delivery={delivery}
                                    onView={setViewing}
                                />
                                <span
                                    className={
                                        'text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1'
                                    }
                                >
                                    <DeliveryStatusBadge
                                        status={delivery.status}
                                    />
                                    {delivery.responseStatus !== null && (
                                        <span className={'tabular-nums'}>
                                            {delivery.responseStatus}
                                        </span>
                                    )}
                                    <DeliveryTime delivery={delivery} />
                                    <span>
                                        <Plural
                                            value={attempts}
                                            one='# attempt'
                                            other='# attempts'
                                        />
                                    </span>
                                </span>
                            </div>
                            <Actions>{renderActions(delivery)}</Actions>
                        </div>
                    )
                }}
                {...tableProps}
            />

            <WebhookFormDialog
                target={editing ? webhook : null}
                close={() => setEditing(false)}
            />
            <WebhookSecretDialog secret={secret} onClose={clearSecret} />
            <DeliveryDialog
                delivery={viewing}
                onClose={() => setViewing(null)}
                onRedeliver={redeliver}
            />
        </>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/webhooks/$webhookUuid'
)({
    component: WebhookDetail,
})

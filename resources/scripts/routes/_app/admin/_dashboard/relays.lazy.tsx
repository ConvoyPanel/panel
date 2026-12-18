import { deleteRelay, relayQueries, useRelays } from '@/features/anchors/api.ts'
import AnchorStatusCell from '@/features/anchors/components/AnchorStatusCell.tsx'
import PanelLinkNotices from '@/features/anchors/components/PanelLinkNotices.tsx'
import RelayDialog, {
    type RelayDialogTarget,
} from '@/features/anchors/components/RelayDialog.tsx'
import type { Relay } from '@/features/anchors/types.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { IconPlus } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { formatDistanceToNowStrict } from 'date-fns'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Badge } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import { Card } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import PageToolbar from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const lastSeen = (relay: Relay) =>
    relay.lastSeenAt
        ? formatDistanceToNowStrict(new Date(relay.lastSeenAt), {
              addSuffix: true,
          })
        : 'Never'

const Relays = () => {
    const { data, isLoading } = useRelays({ perPage: 100 })
    const [target, setTarget] = useState<RelayDialogTarget | null>(null)
    const confirm = useConfirmationStore(state => state.confirm)

    const remove = useMutation({
        mutationFn: deleteRelay,
        onSuccess: async () => {
            toast.add({ title: 'Relay deleted', type: 'success' })
            await queryClient.invalidateQueries({
                queryKey: relayQueries.all(),
            })
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, 'Couldn’t delete the relay.'),
                type: 'error',
            }),
    })

    const confirmAndDelete = async (relay: Relay) => {
        const confirmed = await confirm({
            title: `Delete ${isolate(relay.name)}?`,
            description:
                relay.nodesCount > 0
                    ? `Deleting this relay stops console sessions through it for ${relay.nodesCount === 1 ? 'the node' : `the ${relay.nodesCount} nodes`} that use it.`
                    : 'Deleting this relay removes it from Convoy.',
            confirmText: 'Delete relay',
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) remove.mutate(relay.id)
    }

    const columns: CardTableColumn<Relay>[] = [
        {
            key: 'name',
            header: 'Name',
            cell: relay => (
                <button
                    type={'button'}
                    className={
                        'text-foreground max-w-64 truncate text-left font-medium underline-offset-4 hover:underline'
                    }
                    onClick={() => setTarget({ mode: 'edit', relay })}
                >
                    <bdi>{relay.name}</bdi>
                </button>
            ),
        },
        {
            key: 'role',
            header: '',
            cell: relay => (
                <span className={'flex gap-1'}>
                    {relay.bundled && <Badge>Bundled</Badge>}
                    {relay.isDefault && <Badge variant={'info'}>Default</Badge>}
                </span>
            ),
        },
        {
            key: 'url',
            header: 'Public URL',
            fill: true,
            className:
                'text-muted-foreground hidden max-w-0 truncate @2xl:table-cell',
            headerClassName: 'hidden @2xl:table-cell',
            cell: relay => relay.publicUrl,
        },
        {
            key: 'status',
            header: 'Status',
            className: 'text-muted-foreground',
            cell: relay => <AnchorStatusCell anchor={relay} />,
        },
        {
            key: 'lastSeen',
            header: 'Last seen',
            className:
                'text-muted-foreground hidden whitespace-nowrap @xl:table-cell',
            headerClassName: 'hidden @xl:table-cell',
            cell: lastSeen,
        },
        {
            key: 'nodes',
            header: 'Nodes',
            align: 'right',
            className: 'hidden tabular-nums @xl:table-cell',
            headerClassName: 'hidden @xl:table-cell',
            cell: relay => relay.nodesCount,
        },
        {
            key: 'actions',
            align: 'right',
            cell: relay => (
                <Actions>
                    <DropdownMenuItem
                        onClick={() => setTarget({ mode: 'edit', relay })}
                    >
                        Edit
                    </DropdownMenuItem>
                    {/* The bundled relay enrolls itself and goes with the
                        panel's install, so it has neither. */}
                    {!relay.bundled && (
                        <>
                            <DropdownMenuItem
                                onClick={() =>
                                    setTarget({
                                        mode: 'install',
                                        relayId: relay.id,
                                    })
                                }
                            >
                                Install command
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                variant={'destructive'}
                                onClick={() => confirmAndDelete(relay)}
                            >
                                Delete
                            </DropdownMenuItem>
                        </>
                    )}
                </Actions>
            ),
        },
    ]

    const addButton = (
        <Button onClick={() => setTarget({ mode: 'new' })}>
            <IconPlus className={'size-4'} /> Add relay
        </Button>
    )

    const relays = data?.items ?? []

    return (
        <>
            {/* No relays at all: the empty state is the page (Empty board). */}
            {!isLoading && relays.length === 0 ? (
                <SimpleEmptyState
                    page
                    illustration={'link'}
                    title={'No relays'}
                    description={
                        'Add a relay for nodes that browsers can’t reach.'
                    }
                    action={addButton}
                />
            ) : (
                <>
                    <Heading>Relays</Heading>
                    <PageToolbar actions={addButton} />
                    {relays.map(relay => (
                        <PanelLinkNotices
                            key={relay.id}
                            kind={'relay'}
                            name={relay.name}
                            tlsMode={relay.panelTlsMode}
                            keyStatus={relay.panelKeyStatus}
                            pinCommand={relay.panelKeyCommand}
                            bundled={relay.bundled}
                        />
                    ))}
                    {isLoading ? (
                        <Skeleton className={'rounded-tray h-40'} />
                    ) : (
                        <Card>
                            <CardTable
                                caption={'Relays'}
                                rows={relays}
                                rowKey={relay => String(relay.id)}
                                columns={columns}
                            />
                        </Card>
                    )}
                </>
            )}

            <RelayDialog target={target} setTarget={setTarget} />
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/relays')({
    component: Relays,
})

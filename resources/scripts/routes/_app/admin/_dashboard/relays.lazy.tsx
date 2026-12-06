import { deleteRelay, relayQueries, useRelays } from '@/features/anchors/api.ts'
import AnchorStatusCell from '@/features/anchors/components/AnchorStatusCell.tsx'
import RelayDialog, {
    type RelayDialogTarget,
} from '@/features/anchors/components/RelayDialog.tsx'
import type { Relay } from '@/features/anchors/types.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { IconBroadcast, IconPlus } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import PageToolbar from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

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
                title: getApiErrorMessage(e, 'Failed to delete relay'),
                type: 'error',
            }),
    })

    const confirmAndDelete = async (relay: Relay) => {
        const confirmed = await confirm({
            title: 'Delete relay',
            description: `Delete ${relay.name}? The relay stops working once it is deleted.`,
            confirmText: 'Delete',
            cancelText: 'Cancel',
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) remove.mutate(relay.id)
    }

    const columns: CardTableColumn<Relay>[] = [
        {
            key: 'name',
            header: 'Relay',
            fill: true,
            cell: relay => (
                <div className={'flex min-w-0 flex-col'}>
                    <button
                        type={'button'}
                        className={
                            'truncate text-left font-medium hover:underline'
                        }
                        onClick={() => setTarget({ mode: 'edit', relay })}
                    >
                        {relay.name}
                    </button>
                    {relay.publicUrl && (
                        <p
                            className={
                                'text-muted-foreground truncate font-mono text-xs'
                            }
                        >
                            {relay.publicUrl}
                        </p>
                    )}
                </div>
            ),
        },
        {
            key: 'status',
            header: 'Status',
            cell: relay => <AnchorStatusCell anchor={relay} />,
        },
        {
            key: 'nodes',
            header: 'Nodes',
            align: 'right',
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
                    <DropdownMenuItem
                        onClick={() =>
                            setTarget({ mode: 'install', relayId: relay.id })
                        }
                    >
                        Install command
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => confirmAndDelete(relay)}
                    >
                        Delete
                    </DropdownMenuItem>
                </Actions>
            ),
        },
    ]

    const addButton = (
        <Button onClick={() => setTarget({ mode: 'new' })}>
            <IconPlus className={'size-4'} /> Add relay
        </Button>
    )

    return (
        <>
            <Heading>Relays</Heading>
            <PageToolbar actions={addButton} />
            {isLoading ? (
                <Skeleton className={'h-64'} />
            ) : (
                <Card>
                    <CardContent className={'p-0'}>
                        <CardTable
                            caption={'Relays'}
                            rows={data?.items ?? []}
                            rowKey={relay => String(relay.id)}
                            columns={columns}
                            empty={
                                <SimpleEmptyState
                                    icon={IconBroadcast}
                                    title={'No relays'}
                                    description={
                                        'A relay carries console sessions for nodes that browsers cannot reach directly.'
                                    }
                                    action={addButton}
                                />
                            }
                        />
                    </CardContent>
                </Card>
            )}

            <RelayDialog target={target} setTarget={setTarget} />
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/relays')({
    component: Relays,
})

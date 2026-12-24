import { deleteRelay, relayQueries, useRelays } from '@/features/anchors/api.ts'
import AnchorStatusCell from '@/features/anchors/components/AnchorStatusCell.tsx'
import PanelLinkAlerts from '@/features/anchors/components/PanelLinkAlerts.tsx'
import PanelLinkNotices from '@/features/anchors/components/PanelLinkNotices.tsx'
import RelayDialog, {
    type RelayDialogTarget,
} from '@/features/anchors/components/RelayDialog.tsx'
import type { Relay } from '@/features/anchors/types.ts'
import Can from '@/features/auth/components/Can.tsx'
import useUrlSort from '@/hooks/use-url-sort.ts'
import { isolate } from '@/utils/bidi.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { createLazyFileRoute } from '@tanstack/react-router'
import { formatDistanceToNowStrict } from 'date-fns'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Badge } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import ListPage from '@/components/ui/ListPage'
import { NoticeList } from '@/components/ui/Notice'
import PageToolbar from '@/components/ui/PageToolbar'
import Actions from '@/components/ui/Table/Actions.tsx'
import LongText from '@/components/ui/Table/LongText.tsx'
import { toast } from '@/components/ui/Toast'

const lastSeen = (relay: Relay) =>
    relay.lastSeenAt
        ? formatDistanceToNowStrict(new Date(relay.lastSeenAt), {
              addSuffix: true,
          })
        : t`Never`

const panelLink = (relay: Relay) => ({
    kind: 'relay' as const,
    name: relay.name,
    tlsMode: relay.panelTlsMode,
    keyStatus: relay.panelKeyStatus,
    pinCommand: relay.panelKeyCommand,
    bundled: relay.bundled,
})

const Relays = () => {
    const { data, isError, refetch } = useRelays({ perPage: 100 })
    const { sorting, setSorting } = useUrlSort()
    const [target, setTarget] = useState<RelayDialogTarget | null>(null)
    const confirm = useConfirmationStore(state => state.confirm)

    const confirmAndDelete = async (relay: Relay) => {
        const name = isolate(relay.name)
        const count = relay.nodesCount

        // The panel refuses it, so there is nothing to confirm.
        if (count > 0) {
            toast.add({
                title: t`Couldn't delete ${name}`,
                description: relay.isDefault
                    ? t`Nodes without a relay of their own use it. Choose another default relay in Settings first.`
                    : plural(count, {
                          one: '# node still uses it. Move the node to another relay first.',
                          other: '# nodes still use it. Move them to another relay first.',
                      }),
                type: 'error',
            })

            return
        }

        const confirmed = await confirm({
            title: t`Delete ${name}?`,
            description: t`Deleting this relay removes it from Convoy.`,
            confirmText: t`Delete relay`,
            confirmButton: { variant: 'destructive' },
            action: () => deleteRelay(relay.id),
            actionError: t`Couldn’t delete the relay.`,
        })

        if (!confirmed) return

        toast.add({ title: t`Relay deleted`, type: 'success' })
        await queryClient.invalidateQueries({ queryKey: relayQueries.all() })
    }

    const columns: CardTableColumn<Relay>[] = [
        {
            key: 'name',
            sortBy: relay => relay.name,
            header: t`Name`,
            cell: relay => (
                <Can
                    permission='anchors.manage'
                    fallback={<LongText>{relay.name}</LongText>}
                >
                    <button
                        type={'button'}
                        className={
                            'text-foreground max-w-64 truncate text-left font-medium underline-offset-4 hover:underline'
                        }
                        onClick={() => setTarget({ mode: 'edit', relay })}
                    >
                        <LongText>{relay.name}</LongText>
                    </button>
                </Can>
            ),
        },
        {
            key: 'role',
            phone: 'title',
            header: '',
            cell: relay => (
                <span className={'flex gap-1'}>
                    {relay.bundled && (
                        <Badge>
                            <Trans>Bundled</Trans>
                        </Badge>
                    )}
                    {relay.isDefault && (
                        <Badge variant={'info'}>
                            <Trans>Default</Trans>
                        </Badge>
                    )}
                </span>
            ),
        },
        {
            key: 'url',
            sortBy: relay => relay.publicUrl,
            header: t`Public URL`,
            fill: true,
            className:
                'text-muted-foreground hidden max-w-0 truncate @2xl:table-cell',
            headerClassName: 'hidden @2xl:table-cell',
            cell: relay => relay.publicUrl,
        },
        {
            key: 'status',
            header: t`Status`,
            className: 'text-muted-foreground',
            cell: relay => <AnchorStatusCell anchor={relay} />,
        },
        {
            key: 'lastSeen',
            phone: 'labeled',
            sortBy: relay => relay.lastSeenAt,
            header: t`Last seen`,
            className:
                'text-muted-foreground hidden whitespace-nowrap @xl:table-cell',
            headerClassName: 'hidden @xl:table-cell',
            cell: lastSeen,
        },
        {
            key: 'nodes',
            phone: 'labeled',
            sortBy: relay => relay.nodesCount,
            header: t`Nodes`,
            align: 'right',
            className: 'hidden tabular-nums @xl:table-cell',
            headerClassName: 'hidden @xl:table-cell',
            cell: relay => relay.nodesCount,
        },
        {
            key: 'actions',
            align: 'right',
            cell: relay => (
                <Actions permission='anchors.manage'>
                    <DropdownMenuItem
                        onClick={() => setTarget({ mode: 'edit', relay })}
                    >
                        <Trans>Edit</Trans>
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
                                <Trans>Install command</Trans>
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                variant={'destructive'}
                                onClick={() => confirmAndDelete(relay)}
                            >
                                <Trans>Delete</Trans>
                            </DropdownMenuItem>
                        </>
                    )}
                </Actions>
            ),
        },
    ]

    const addButton = (
        <Can permission='anchors.manage'>
            <Button onClick={() => setTarget({ mode: 'new' })}>
                <IconPlus className={'size-4'} />
                <Trans>Add relay</Trans>
            </Button>
        </Can>
    )

    const relays = data?.items

    return (
        <ListPage
            title={<Trans>Relays</Trans>}
            count={relays?.length}
            isLoading={!data && !isError}
            empty={{
                illustration: 'link',
                title: t`No relays`,
                description: t`Add a relay for nodes that browsers can’t reach.`,
                action: addButton,
                permission: 'anchors.manage',
            }}
            dialogs={<RelayDialog target={target} setTarget={setTarget} />}
        >
            <PageToolbar actions={addButton}>
                <NoticeList>
                    {relays?.map(relay => (
                        <PanelLinkNotices
                            key={relay.id}
                            {...panelLink(relay)}
                        />
                    ))}
                </NoticeList>
            </PageToolbar>
            {relays?.map(relay => (
                <PanelLinkAlerts key={relay.id} {...panelLink(relay)} />
            ))}
            {isError && !relays ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : (
                <Card>
                    <CardTable
                        stackOnPhone
                        caption={t`Relays`}
                        rows={relays}
                        rowKey={relay => String(relay.id)}
                        columns={columns}
                        sorting={sorting}
                        setSorting={setSorting}
                    />
                </Card>
            )}
        </ListPage>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/relays')({
    component: Relays,
})

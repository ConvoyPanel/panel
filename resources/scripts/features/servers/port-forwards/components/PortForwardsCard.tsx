import { useServer } from '@/features/servers/detail/api.ts'
import {
    PortForward,
    PortForwardSettings,
    deletePortForward,
    portForwardQueries,
    protocolLabels,
    usePortForwards,
} from '@/features/servers/port-forwards/api.ts'
import PortForwardDialog from '@/features/servers/port-forwards/components/PortForwardDialog.tsx'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { useLingui } from '@lingui/react/macro'
import { IconArrowsLeftRight, IconPlus } from '@tabler/icons-react'
import { useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { CardTable, CardTableColumn } from '@/components/ui/CardTable'
import CopyValue from '@/components/ui/CopyValue.tsx'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'

const unavailableCopy = {
    'no-agent': 'Port forwarding isn’t set up on this server’s node.',
    'no-address': 'This server has no IPv4 address to forward to.',
} as const

/** "3 of 5 used · ports 20000–20999" */
const summary = (settings: PortForwardSettings) =>
    [
        settings.limit !== null
            ? `${settings.forwards.length} of ${settings.limit} used`
            : null,
        settings.rangeStart !== null
            ? `Ports ${settings.rangeStart}–${settings.rangeEnd}`
            : null,
    ]
        .filter(Boolean)
        .join(' · ')

interface Props {
    uuid: string
}

/**
 * Public ports on the node forwarded to this server. Shown only for a server
 * on a bridge with port forwarding, or one that still has forwards from
 * before it was switched off.
 */
const PortForwardsCard = ({ uuid }: Props) => {
    const { t } = useLingui()
    const { data: server } = useServer(uuid)
    const canRead = !!server?.permissions.includes('firewall.read')
    const canManage = !!server?.permissions.includes('firewall.update')

    const {
        data: settings,
        isError,
        error,
        refetch,
    } = usePortForwards(uuid, canRead)
    const mutate = useQueryMutator<PortForwardSettings>(
        portForwardQueries.all(uuid)
    )
    const confirm = useConfirmationStore(state => state.confirm)

    const [dialogOpen, setDialogOpen] = useState(false)
    const [editing, setEditing] = useState<PortForward | null>(null)

    if (!canRead) return null

    if (isError && !settings) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle>Port forwards</CardTitle>
                </CardHeader>
                <CardContent>
                    <CollectionErrorState error={error} onRetry={refetch} />
                </CardContent>
            </Card>
        )
    }

    // Most servers aren't behind NAT; for them there is no card at all, so
    // nothing is drawn while that is being found out.
    if (
        !settings ||
        (settings.unavailableReason === 'not-enabled' &&
            settings.forwards.length === 0)
    ) {
        return null
    }

    const isAvailable = settings.unavailableReason === null
    const isFull =
        settings.limit !== null && settings.forwards.length >= settings.limit

    const remove = async (forward: PortForward) => {
        const confirmed = await confirm({
            title: `Delete the forward on port ${forward.publicPort}?`,
            confirmText: 'Delete',
            confirmButton: { variant: 'destructive' },
        })

        if (!confirmed) return

        try {
            await deletePortForward(uuid, forward.id)
            await mutate(
                current =>
                    current && {
                        ...current,
                        forwards: current.forwards.filter(
                            item => item.id !== forward.id
                        ),
                    },
                false
            )
            toast.add({ title: 'Port forward deleted', type: 'success' })
        } catch (e) {
            toast.add({
                title: getApiErrorMessage(
                    e,
                    'Couldn’t delete the port forward.'
                ),
                type: 'error',
            })
        }
    }

    const openDialog = (forward: PortForward | null) => {
        setEditing(forward)
        setDialogOpen(true)
    }

    const columns: CardTableColumn<PortForward>[] = [
        {
            key: 'public',
            header: 'Public',
            className: 'max-sm:w-full sm:whitespace-nowrap',
            headerClassName: 'max-sm:w-full',
            cell: forward => (
                <>
                    {settings.publicAddress ? (
                        <CopyValue
                            label={'Public address'}
                            value={`${settings.publicAddress}:${forward.publicPort}`}
                            className={'max-sm:break-all'}
                        />
                    ) : (
                        <span className={'tabular-nums'}>
                            {forward.publicPort}
                        </span>
                    )}
                    {/* The other columns, which don't fit beside it on a
                        phone. */}
                    <span
                        className={
                            'text-muted-foreground text-hint block break-words sm:hidden'
                        }
                    >
                        {[
                            t`To port ${forward.privatePort}`,
                            protocolLabels[forward.protocol],
                            forward.description,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </span>
                    {forward.isRefused && (
                        <span
                            className={
                                'text-danger-text text-hint block break-words whitespace-normal'
                            }
                        >
                            {forward.refusedReason
                                ? t`Not working: ${forward.refusedReason}`
                                : t`Not working. The node can’t use this port, so choose another.`}
                        </span>
                    )}
                </>
            ),
        },
        {
            key: 'server',
            header: 'Server port',
            className: 'whitespace-nowrap tabular-nums max-sm:hidden',
            headerClassName: 'max-sm:hidden',
            cell: forward => forward.privatePort,
        },
        {
            key: 'protocol',
            header: 'Protocol',
            className: 'whitespace-nowrap max-sm:hidden',
            headerClassName: 'max-sm:hidden',
            cell: forward => protocolLabels[forward.protocol],
        },
        {
            key: 'description',
            header: 'Description',
            fill: true,
            className: 'text-muted-foreground max-w-0 truncate max-sm:hidden',
            headerClassName: 'max-sm:hidden',
            cell: forward => forward.description,
        },
        ...(canManage
            ? [
                  {
                      key: 'actions',
                      align: 'right' as const,
                      cell: (forward: PortForward) => (
                          <Actions>
                              <DropdownMenuItem
                                  disabled={!isAvailable}
                                  onClick={() => openDialog(forward)}
                              >
                                  Edit
                              </DropdownMenuItem>
                              <DropdownMenuSeparator />
                              <DropdownMenuItem
                                  variant={'destructive'}
                                  onClick={() => remove(forward)}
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
            <CardHeader>
                <CardTitle>Port forwards</CardTitle>
                <CardDescription>{summary(settings) || null}</CardDescription>
                {canManage && isAvailable && (
                    <CardAction>
                        <Button
                            size={'sm'}
                            variant={'outline'}
                            disabled={isFull}
                            title={
                                isFull
                                    ? `This server can have ${settings.limit} port forwards.`
                                    : undefined
                            }
                            onClick={() => openDialog(null)}
                        >
                            <IconPlus className={'size-4'} /> Add
                        </Button>
                    </CardAction>
                )}
            </CardHeader>
            {settings.unavailableReason &&
                settings.unavailableReason !== 'not-enabled' && (
                    <CardContent>
                        <p className={'text-muted-foreground text-sm'}>
                            {unavailableCopy[settings.unavailableReason]}
                        </p>
                    </CardContent>
                )}
            <CardTable
                rows={settings.forwards}
                columns={columns}
                rowKey={forward => forward.id}
                caption={'Port forwards'}
                empty={
                    <SimpleEmptyState
                        className={'py-6'}
                        illustration={'none'}
                        icon={IconArrowsLeftRight}
                        title={'No port forwards'}
                        description={
                            isAvailable && canManage
                                ? 'Add one to reach a port on this server from the internet.'
                                : undefined
                        }
                    />
                }
            />
            {canManage && (
                <PortForwardDialog
                    uuid={uuid}
                    settings={settings}
                    open={dialogOpen}
                    onOpenChange={setDialogOpen}
                    forward={editing}
                />
            )}
        </Card>
    )
}

export default PortForwardsCard

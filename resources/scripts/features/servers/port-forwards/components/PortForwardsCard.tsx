import { formerly } from '@/features/servers/address-change.ts'
import { WasLine } from '@/features/servers/components/Was.tsx'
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
import { withPort } from '@/utils/addresses.ts'
import { msg, plural, t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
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
    'no-agent': msg`Port forwarding isn’t set up on this server’s node.`,
    'no-address': msg`This server has no IPv4 address to forward to.`,
} as const

/** "3 of 5 used · ports 20000–20999" */
const summary = ({
    forwards,
    limit,
    rangeStart,
    rangeEnd,
}: PortForwardSettings) => {
    const used = forwards.length

    return [
        limit !== null ? t`${used} of ${limit} used` : null,
        rangeStart !== null && rangeEnd !== null
            ? t`Ports ${rangeStart}–${rangeEnd}`
            : null,
    ]
        .filter(Boolean)
        .join(' · ')
}

/** Where a forward answered before the server was moved. */
const FormerEndpoint = ({ value }: { value?: string }) =>
    value && (
        <span className={'block'}>
            <WasLine>{value}</WasLine>
        </span>
    )

interface Props {
    uuid: string
}

/**
 * Public ports on the node forwarded to this server. Shown only for a server
 * on a bridge with port forwarding, or one that still has forwards from
 * before it was switched off.
 */
const PortForwardsCard = ({ uuid }: Props) => {
    const { i18n } = useLingui()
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
                    <CardTitle>
                        <Trans>Port forwards</Trans>
                    </CardTitle>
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

    const { limit } = settings

    const remove = async (forward: PortForward) => {
        const port = forward.publicPort
        const confirmed = await confirm({
            title: t`Delete the forward on port ${port}?`,
            confirmText: t`Delete`,
            confirmButton: { variant: 'destructive' },
            action: () => deletePortForward(uuid, forward.id),
            actionError: t`Couldn’t delete the port forward.`,
        })

        if (!confirmed) return

        toast.add({ title: t`Port forward deleted`, type: 'success' })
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
    }

    const openDialog = (forward: PortForward | null) => {
        setEditing(forward)
        setDialogOpen(true)
    }

    /** Where a forward answers, or its port alone while no address is known. */
    const endpoint = (port: number) => {
        // A node is reached at its name or address, an IPv6 one in brackets.
        const address = settings?.publicAddress?.replace(/^\[|\]$/g, '')

        return address ? withPort(address, port) : String(port)
    }

    const columns: CardTableColumn<PortForward>[] = [
        {
            key: 'public',
            header: t`Public`,
            className: 'max-sm:w-full sm:whitespace-nowrap',
            headerClassName: 'max-sm:w-full',
            cell: ({ publicPort, privatePort, refusedReason, ...forward }) => (
                <>
                    {settings.publicAddress ? (
                        <CopyValue
                            label={t`Public address`}
                            value={endpoint(publicPort)}
                            className={'max-sm:break-all'}
                        />
                    ) : (
                        <span className={'tabular-nums'}>{publicPort}</span>
                    )}
                    <FormerEndpoint
                        value={formerly(server, endpoint(publicPort))}
                    />
                    {/* The other columns, which don't fit beside it on a
                        phone. */}
                    <span
                        className={
                            'text-muted-foreground text-hint block break-words sm:hidden'
                        }
                    >
                        {[
                            t`To port ${privatePort}`,
                            i18n._(protocolLabels[forward.protocol]),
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
                            {refusedReason
                                ? t`Not working: ${refusedReason}`
                                : t`Not working. The node can’t use this port, so choose another.`}
                        </span>
                    )}
                </>
            ),
        },
        {
            key: 'server',
            header: t`Server port`,
            className: 'whitespace-nowrap tabular-nums max-sm:hidden',
            headerClassName: 'max-sm:hidden',
            cell: forward => forward.privatePort,
        },
        {
            key: 'protocol',
            header: t`Protocol`,
            className: 'whitespace-nowrap max-sm:hidden',
            headerClassName: 'max-sm:hidden',
            cell: forward => i18n._(protocolLabels[forward.protocol]),
        },
        {
            key: 'description',
            header: t`Description`,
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
                                  <Trans>Edit</Trans>
                              </DropdownMenuItem>
                              <DropdownMenuSeparator />
                              <DropdownMenuItem
                                  variant={'destructive'}
                                  onClick={() => remove(forward)}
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
            <CardHeader>
                <CardTitle>
                    <Trans>Port forwards</Trans>
                </CardTitle>
                <CardDescription>{summary(settings) || null}</CardDescription>
                {canManage && isAvailable && (
                    <CardAction>
                        <Button
                            size={'sm'}
                            variant={'outline'}
                            disabled={isFull}
                            title={
                                isFull && limit !== null
                                    ? plural(limit, {
                                          one: 'This server can have # port forward.',
                                          other: 'This server can have # port forwards.',
                                      })
                                    : undefined
                            }
                            onClick={() => openDialog(null)}
                        >
                            <IconPlus className={'size-4'} />
                            <Trans>Add</Trans>
                        </Button>
                    </CardAction>
                )}
            </CardHeader>
            {settings.unavailableReason &&
                settings.unavailableReason !== 'not-enabled' && (
                    <CardContent>
                        <p className={'text-muted-foreground text-sm'}>
                            {i18n._(
                                unavailableCopy[settings.unavailableReason]
                            )}
                        </p>
                    </CardContent>
                )}
            <CardTable
                rows={settings.forwards}
                columns={columns}
                rowKey={forward => forward.id}
                caption={t`Port forwards`}
                empty={
                    <SimpleEmptyState
                        className={'py-6'}
                        illustration={'none'}
                        icon={IconArrowsLeftRight}
                        title={t`No port forwards`}
                        description={
                            isAvailable && canManage
                                ? t`Add one to reach a port on this server from the internet.`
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

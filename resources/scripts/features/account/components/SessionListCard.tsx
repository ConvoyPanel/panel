import {
    type Session,
    revokeOtherSessions,
    revokeSession,
    sessionQueries,
    useSessions,
} from '@/features/account/sessions/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { IconDeviceLaptop } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { formatDistanceToNow } from 'date-fns'
import { useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Tag } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardFooter,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import ConfirmWithAuthDialog from '@/components/ui/Dialog/ConfirmWithAuthDialog.tsx'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/Sheet'
import Skeleton from '@/components/ui/Skeleton.tsx'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'

/** Sessions shown in the card; the rest open in a sheet, so the card never grows. */
const MAX_VISIBLE = 5

/** A device's mark: a laptop glyph on a neutral tile. */
const DeviceGlyph = () => (
    <span
        aria-hidden
        className={
            'bg-hover text-muted-foreground grid size-6 shrink-0 place-items-center rounded-[5px]'
        }
    >
        <IconDeviceLaptop className={'size-4'} stroke={1.75} />
    </span>
)

/** "Active 5 minutes ago". */
const lastActive = (session: Session) =>
    `Active ${formatDistanceToNow(session.lastActiveAt, { addSuffix: true })}`

const SessionListCard = () => {
    const confirm = useConfirmationStore(state => state.confirm)
    const mutate = useQueryMutator<Session[]>(sessionQueries.all())

    const { data: sessions, isLoading, isError, refetch } = useSessions()
    const [showAll, setShowAll] = useState(false)
    // How many other sessions the open confirmation is about; null when it's
    // closed.
    const [othersToRevoke, setOthersToRevoke] = useState<number | null>(null)

    // This device first, so the card always shows it. The rest keep the
    // API's order, most recently active first.
    const ordered = sessions && [
        ...sessions.filter(session => session.isCurrent),
        ...sessions.filter(session => !session.isCurrent),
    ]

    const { mutate: revoke } = useMutation({
        mutationFn: (session: Session) => revokeSession(session.id),
        onSuccess: (_, session) => {
            mutate(list => list?.filter(s => s.id !== session.id))
            toast.add({ title: 'Session revoked', type: 'success' })
        },
        onError: () =>
            toast.add({ title: "Couldn't revoke the session", type: 'error' }),
    })

    const { mutateAsync: revokeOthers } = useMutation({
        mutationFn: revokeOtherSessions,
        onSuccess: () => {
            mutate(list => list?.filter(s => s.isCurrent))
            toast.add({ title: 'Other sessions revoked', type: 'success' })
        },
        onError: () =>
            toast.add({
                title: "Couldn't revoke the other sessions",
                type: 'error',
            }),
    })

    const handleRevoke = async (session: Session) => {
        const confirmed = await confirm({
            title: 'Revoke this session?',
            description: `${session.device} would be signed out immediately.`,
            confirmText: 'Revoke',
            confirmButton: { variant: 'destructive' },
        })
        if (!confirmed) return

        revoke(session)
    }

    const others = sessions?.filter(session => !session.isCurrent).length ?? 0

    // No column labels: a device, an address and "Active 5 minutes ago" each
    // say what they are.
    const columns: CardTableColumn<Session>[] = [
        {
            key: 'device',
            fill: true,
            // `max-w-0` lets the name truncate instead of widening the table.
            className: 'max-w-0',
            cell: session => (
                <span className={'flex min-w-0 items-center gap-3'}>
                    <DeviceGlyph />
                    <span className={'flex min-w-0 flex-col'}>
                        <span className={'flex min-w-0 items-center gap-2'}>
                            <span className={'truncate font-medium'}>
                                {session.device}
                            </span>
                            {session.isCurrent && <Tag>This device</Tag>}
                        </span>
                        {/* On a phone the address and activity columns
                            fold into a second line. */}
                        <span
                            className={
                                'text-hint text-muted-foreground truncate sm:hidden'
                            }
                        >
                            {lastActive(session)}
                        </span>
                    </span>
                </span>
            ),
        },
        {
            key: 'ip',
            className:
                'text-muted-foreground whitespace-nowrap tabular-nums max-sm:hidden',
            cell: session => session.ipAddress ?? 'Unknown address',
        },
        {
            key: 'active',
            className: 'text-muted-foreground whitespace-nowrap max-sm:hidden',
            cell: lastActive,
        },
        {
            key: 'actions',
            // This device signs out from the account menu, not from here.
            cell: session =>
                session.isCurrent ? (
                    <span className={'block w-5'} />
                ) : (
                    <Actions>
                        <DropdownMenuItem
                            variant={'destructive'}
                            onClick={() => handleRevoke(session)}
                        >
                            Revoke
                        </DropdownMenuItem>
                    </Actions>
                ),
        },
    ]

    return (
        <>
            <Card>
                <CardHeader>
                    <CardTitle>Sessions</CardTitle>
                    {others > 0 && (
                        <CardAction>
                            <Button
                                variant={'outline'}
                                onClick={() => setOthersToRevoke(others)}
                            >
                                Revoke other sessions
                            </Button>
                        </CardAction>
                    )}
                </CardHeader>
                {isError && !sessions ? (
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                ) : isLoading || !ordered ? (
                    <CardContent variant={'rows'}>
                        <CardRow className={'min-h-12'}>
                            <Skeleton className={'h-5 w-full'} />
                        </CardRow>
                    </CardContent>
                ) : (
                    <>
                        <CardTable
                            caption={'Sessions'}
                            rows={ordered.slice(0, MAX_VISIBLE)}
                            rowKey={session => session.id}
                            columns={columns}
                            empty={
                                <SimpleEmptyState
                                    illustration={'none'}
                                    icon={IconDeviceLaptop}
                                    title={'No sessions'}
                                />
                            }
                        />
                        {ordered.length > MAX_VISIBLE && (
                            <CardFooter>
                                <span>
                                    {MAX_VISIBLE} of{' '}
                                    {ordered.length.toLocaleString('en-US')}
                                </span>
                                <Button
                                    variant={'outline'}
                                    onClick={() => setShowAll(true)}
                                >
                                    Show all
                                </Button>
                            </CardFooter>
                        )}
                    </>
                )}

                <Sheet open={showAll} onOpenChange={setShowAll}>
                    <SheetContent
                        side={'right'}
                        className={'flex w-full flex-col sm:max-w-2xl'}
                    >
                        <SheetHeader>
                            <SheetTitle>Sessions</SheetTitle>
                        </SheetHeader>
                        <div
                            className={
                                'min-h-0 flex-1 overflow-y-auto overscroll-contain'
                            }
                        >
                            <Card>
                                <CardTable
                                    caption={'Sessions'}
                                    rows={ordered ?? []}
                                    rowKey={session => session.id}
                                    columns={columns}
                                />
                            </Card>
                        </div>
                    </SheetContent>
                </Sheet>
            </Card>

            {/* Revoking every other session is behind RequireIdentityConfirmation,
            so it needs the gate the plain confirm() alert can't carry. */}
            <ConfirmWithAuthDialog
                subject={othersToRevoke}
                onClose={() => setOthersToRevoke(null)}
                title={'Revoke all other sessions?'}
                description={count =>
                    count === 1
                        ? '1 other session would be signed out immediately.'
                        : `${count.toLocaleString('en-US')} other sessions would be signed out immediately.`
                }
                confirmText={'Revoke all'}
                onConfirm={() => revokeOthers()}
            />
        </>
    )
}

export default SessionListCard

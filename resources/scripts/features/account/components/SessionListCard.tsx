import {
    type Session,
    revokeOtherSessions,
    revokeSession,
    sessionQueries,
    useSessions,
} from '@/features/account/sessions/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import {
    IconDeviceLaptop,
    IconDeviceMobile,
    IconDeviceTablet,
    IconShieldLock,
} from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { formatDistanceToNow } from 'date-fns'
import { useState } from 'react'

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

const deviceIcons = {
    phone: IconDeviceMobile,
    tablet: IconDeviceTablet,
    computer: IconDeviceLaptop,
}

/** A device's mark: its glyph on a neutral tile. */
const DeviceGlyph = ({ icon: Icon }: { icon: typeof IconDeviceLaptop }) => (
    <span
        aria-hidden
        className={
            'bg-hover text-muted-foreground grid size-6 shrink-0 place-items-center rounded-[5px]'
        }
    >
        <Icon className={'size-4'} stroke={1.75} />
    </span>
)

/** "Active 5 minutes ago". */
const lastActive = (session: Session) => {
    const when = formatDistanceToNow(session.lastActiveAt, { addSuffix: true })

    return t`Active ${when}`
}

const address = (session: Session) =>
    session.isStaff ? null : (session.ipAddress ?? t`Unknown address`)

const SessionListCard = () => {
    const { i18n } = useLingui()
    const mutate = useQueryMutator<Session[]>(sessionQueries.all())

    const { data: sessions, isLoading, isError, refetch } = useSessions()
    const [showAll, setShowAll] = useState(false)
    const [sessionToRevoke, setSessionToRevoke] = useState<Session | null>(null)
    // How many other sessions the open confirmation is about; null when it's
    // closed.
    const [othersToRevoke, setOthersToRevoke] = useState<number | null>(null)

    // This device first, so the card always shows it. The rest keep the
    // API's order, most recently active first.
    const ordered = sessions && [
        ...sessions.filter(session => session.isCurrent),
        ...sessions.filter(session => !session.isCurrent),
    ]

    const { mutateAsync: revoke } = useMutation({
        mutationFn: (session: Session) => revokeSession(session.id),
        onSuccess: (_, session) => {
            mutate(list => list?.filter(s => s.id !== session.id))
            toast.add({ title: t`Session revoked`, type: 'success' })
        },
        onError: e =>
            toast.add({
                title: t`Couldn't revoke the session`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    const { mutateAsync: revokeOthers } = useMutation({
        mutationFn: revokeOtherSessions,
        onSuccess: () => {
            mutate(list => list?.filter(s => s.isCurrent))
            toast.add({ title: t`Other sessions revoked`, type: 'success' })
        },
        onError: e =>
            toast.add({
                title: t`Couldn't revoke the other sessions`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    const total = i18n.number(sessions?.length ?? 0)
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
                    <DeviceGlyph
                        icon={
                            session.isStaff
                                ? IconShieldLock
                                : deviceIcons[session.deviceKind]
                        }
                    />
                    <span className={'flex min-w-0 flex-col'}>
                        <span className={'flex min-w-0 items-center gap-2'}>
                            <span className={'truncate font-medium'}>
                                {session.device}
                            </span>
                            {session.isCurrent && (
                                <Tag>
                                    <Trans>This device</Trans>
                                </Tag>
                            )}
                        </span>
                        {/* Where the card is narrow, which the sidebar
                            makes it on a tablet too, the address and activity
                            columns fold into a second line. */}
                        <span
                            className={
                                'text-hint text-muted-foreground wrap-anywhere @2xl:hidden'
                            }
                        >
                            {[lastActive(session), address(session)]
                                .filter(Boolean)
                                .join(' · ')}
                        </span>
                    </span>
                </span>
            ),
        },
        {
            key: 'ip',
            className:
                'text-muted-foreground whitespace-nowrap tabular-nums @max-2xl:hidden',
            cell: address,
        },
        {
            key: 'active',
            className:
                'text-muted-foreground whitespace-nowrap @max-2xl:hidden',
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
                            onClick={() => setSessionToRevoke(session)}
                        >
                            <Trans>Revoke</Trans>
                        </DropdownMenuItem>
                    </Actions>
                ),
        },
    ]

    return (
        <>
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Sessions</Trans>
                    </CardTitle>
                    {others > 0 && (
                        <CardAction>
                            <Button
                                variant={'outline'}
                                onClick={() => setOthersToRevoke(others)}
                            >
                                <Trans>Revoke other sessions</Trans>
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
                            className={'@container'}
                            caption={t`Sessions`}
                            rows={ordered.slice(0, MAX_VISIBLE)}
                            rowKey={session => session.id}
                            columns={columns}
                            empty={
                                <SimpleEmptyState
                                    illustration={'none'}
                                    icon={IconDeviceLaptop}
                                    title={t`No sessions`}
                                />
                            }
                        />
                        {ordered.length > MAX_VISIBLE && (
                            <CardFooter>
                                <span>
                                    <Trans>
                                        {MAX_VISIBLE} of {total}
                                    </Trans>
                                </span>
                                <Button
                                    variant={'outline'}
                                    onClick={() => setShowAll(true)}
                                >
                                    <Trans>Show all</Trans>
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
                            <SheetTitle>
                                <Trans>Sessions</Trans>
                            </SheetTitle>
                        </SheetHeader>
                        <div
                            className={
                                'min-h-0 flex-1 overflow-y-auto overscroll-contain'
                            }
                        >
                            <Card>
                                <CardTable
                                    className={'@container'}
                                    caption={t`Sessions`}
                                    rows={ordered ?? []}
                                    rowKey={session => session.id}
                                    columns={columns}
                                />
                            </Card>
                        </div>
                    </SheetContent>
                </Sheet>
            </Card>

            {/* Revoking is behind RequireIdentityConfirmation, so it needs the
                gate the plain confirm() alert can't carry. */}
            <ConfirmWithAuthDialog
                subject={sessionToRevoke}
                onClose={() => setSessionToRevoke(null)}
                title={t`Revoke this session?`}
                description={({ device }) =>
                    t`${device} would be signed out immediately.`
                }
                confirmText={t`Revoke`}
                onConfirm={revoke}
            />
            <ConfirmWithAuthDialog
                subject={othersToRevoke}
                onClose={() => setOthersToRevoke(null)}
                title={t`Revoke all other sessions?`}
                description={count =>
                    plural(count, {
                        one: '# other session would be signed out immediately.',
                        other: '# other sessions would be signed out immediately.',
                    })
                }
                confirmText={t`Revoke all`}
                onConfirm={() => revokeOthers()}
            />
        </>
    )
}

export default SessionListCard

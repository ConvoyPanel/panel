import {
    deleteEnrollmentKey,
    enrollmentKeyQueries,
    revokeEnrollmentKey,
    useEnrollmentKeys,
} from '@/features/anchors/api.ts'
import type { EnrollmentKey } from '@/features/anchors/types.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import type { I18n, MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { format, formatDistanceToNow } from 'date-fns'
import type { ReactNode } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Card } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { StatusDot, type StatusTone } from '@/components/ui/Status'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'

const statuses: Record<
    App.Enums.Anchor.EnrollmentKeyStatus,
    { label: MessageDescriptor; tone: StatusTone }
> = {
    active: { label: msg`Active`, tone: 'success' },
    revoked: { label: msg`Revoked`, tone: 'neutral' },
    expired: { label: msg`Expired`, tone: 'neutral' },
    exhausted: { label: msg`Used up`, tone: 'neutral' },
}

const relative = (value: string) =>
    formatDistanceToNow(new Date(value), { addSuffix: true })

const columns = (
    i18n: I18n,
    renderActions: (key: EnrollmentKey) => ReactNode
): CardTableColumn<EnrollmentKey>[] => [
    {
        key: 'name',
        fill: true,
        cell: key => (
            <span className={'text-foreground font-medium'}>{key.name}</span>
        ),
    },
    {
        key: 'status',
        header: <Trans>Status</Trans>,
        className: 'whitespace-nowrap',
        cell: key => (
            <StatusDot
                tone={statuses[key.status].tone}
                className={'text-muted-foreground'}
            >
                {i18n._(statuses[key.status].label)}
            </StatusDot>
        ),
    },
    {
        key: 'uses',
        header: <Trans>Uses</Trans>,
        className:
            'text-muted-foreground hidden whitespace-nowrap tabular-nums @lg:table-cell',
        headerClassName: 'hidden @lg:table-cell',
        cell: ({ uses, maxUses }) =>
            maxUses === null ? (
                uses
            ) : (
                <Trans>
                    {uses} of {maxUses}
                </Trans>
            ),
    },
    {
        key: 'expires',
        header: <Trans>Expires</Trans>,
        className:
            'text-muted-foreground hidden whitespace-nowrap @md:table-cell',
        headerClassName: 'hidden @md:table-cell',
        cell: key =>
            key.expiresAt === null ? (
                <Trans context={'expires'}>Never</Trans>
            ) : (
                <span title={format(new Date(key.expiresAt), 'PPp')}>
                    {relative(key.expiresAt)}
                </span>
            ),
    },
    {
        key: 'actions',
        align: 'right',
        cell: key => <Actions>{renderActions(key)}</Actions>,
    },
]

/**
 * The keys that enroll hosts with Anchor, newest first. An active key can be
 * revoked. A key that can't enroll anything any more can be deleted; the API
 * refuses to delete an active one, so revoking always comes first.
 */
const EnrollmentKeysCard = () => {
    const { t, i18n } = useLingui()
    const confirm = useConfirmationStore(store => store.confirm)
    const { data, isLoading } = useEnrollmentKeys()

    const refresh = () =>
        queryClient.invalidateQueries({ queryKey: enrollmentKeyQueries.all() })

    const revoke = useMutation({
        mutationFn: (key: EnrollmentKey) => revokeEnrollmentKey(key.id),
        onSuccess: async () => {
            toast.add({ title: t`Enrollment key revoked`, type: 'success' })
            await refresh()
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't revoke the key`),
                type: 'error',
            }),
    })

    const remove = useMutation({
        mutationFn: (key: EnrollmentKey) => deleteEnrollmentKey(key.id),
        onSuccess: async () => {
            toast.add({ title: t`Enrollment key deleted`, type: 'success' })
            await refresh()
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't delete the key`),
                type: 'error',
            }),
    })

    const confirmRevoke = async (key: EnrollmentKey) => {
        const name = isolate(key.name)
        const confirmed = await confirm({
            title: t`Revoke ${name}?`,
            description: t`Hosts can't enroll with this key any more. Nodes that already enrolled with it keep working.`,
            confirmText: t`Revoke`,
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) revoke.mutate(key)
    }

    const confirmDelete = async (key: EnrollmentKey) => {
        const name = isolate(key.name)
        const confirmed = await confirm({
            title: t`Delete ${name}?`,
            description: t`Deleting this key removes it from Convoy. Nodes that enrolled with it keep working.`,
            confirmText: t`Delete`,
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) remove.mutate(key)
    }

    const renderActions = (key: EnrollmentKey) =>
        key.status === 'active' ? (
            <DropdownMenuItem
                variant={'destructive'}
                disabled={revoke.isPending}
                onClick={() => confirmRevoke(key)}
            >
                <Trans>Revoke</Trans>
            </DropdownMenuItem>
        ) : (
            <DropdownMenuItem
                variant={'destructive'}
                disabled={remove.isPending}
                onClick={() => confirmDelete(key)}
            >
                <Trans>Delete</Trans>
            </DropdownMenuItem>
        )

    if (isLoading) return <Skeleton className={'rounded-tray h-48'} />

    return (
        <Card>
            <CardTable
                title={t`Enrollment keys`}
                caption={t`Enrollment keys`}
                rows={data?.items ?? []}
                rowKey={key => key.id}
                columns={columns(i18n, renderActions)}
                empty={
                    <span className={'text-muted-foreground'}>
                        <Trans>No enrollment keys</Trans>
                    </span>
                }
            />
        </Card>
    )
}

export default EnrollmentKeysCard

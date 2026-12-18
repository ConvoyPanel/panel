import {
    deleteEnrollmentKey,
    enrollmentKeyQueries,
    revokeEnrollmentKey,
    useEnrollmentKeys,
} from '@/features/anchors/api.ts'
import type { EnrollmentKey } from '@/features/anchors/types.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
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
    { label: string; tone: StatusTone }
> = {
    active: { label: 'Active', tone: 'success' },
    revoked: { label: 'Revoked', tone: 'neutral' },
    expired: { label: 'Expired', tone: 'neutral' },
    exhausted: { label: 'Used up', tone: 'neutral' },
}

const relative = (value: string) =>
    formatDistanceToNow(new Date(value), { addSuffix: true })

const columns = (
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
        header: 'Status',
        className: 'whitespace-nowrap',
        cell: key => (
            <StatusDot
                tone={statuses[key.status].tone}
                className={'text-muted-foreground'}
            >
                {statuses[key.status].label}
            </StatusDot>
        ),
    },
    {
        key: 'uses',
        header: 'Uses',
        className:
            'text-muted-foreground hidden whitespace-nowrap tabular-nums @lg:table-cell',
        headerClassName: 'hidden @lg:table-cell',
        cell: key =>
            key.maxUses === null ? key.uses : `${key.uses} of ${key.maxUses}`,
    },
    {
        key: 'expires',
        header: 'Expires',
        className:
            'text-muted-foreground hidden whitespace-nowrap @md:table-cell',
        headerClassName: 'hidden @md:table-cell',
        cell: key =>
            key.expiresAt === null ? (
                'Never'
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
    const confirm = useConfirmationStore(store => store.confirm)
    const { data, isLoading } = useEnrollmentKeys()

    const refresh = () =>
        queryClient.invalidateQueries({ queryKey: enrollmentKeyQueries.all() })

    const revoke = useMutation({
        mutationFn: (key: EnrollmentKey) => revokeEnrollmentKey(key.id),
        onSuccess: async () => {
            toast.add({ title: 'Enrollment key revoked', type: 'success' })
            await refresh()
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, "Couldn't revoke the key"),
                type: 'error',
            }),
    })

    const remove = useMutation({
        mutationFn: (key: EnrollmentKey) => deleteEnrollmentKey(key.id),
        onSuccess: async () => {
            toast.add({ title: 'Enrollment key deleted', type: 'success' })
            await refresh()
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, "Couldn't delete the key"),
                type: 'error',
            }),
    })

    const confirmRevoke = async (key: EnrollmentKey) => {
        const confirmed = await confirm({
            title: `Revoke ${isolate(key.name)}?`,
            description:
                "Hosts can't enroll with this key any more. Nodes that already enrolled with it keep working.",
            confirmText: 'Revoke',
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) revoke.mutate(key)
    }

    const confirmDelete = async (key: EnrollmentKey) => {
        const confirmed = await confirm({
            title: `Delete ${isolate(key.name)}?`,
            description:
                'Deleting this key removes it from Convoy. Nodes that enrolled with it keep working.',
            confirmText: 'Delete',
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
                Revoke
            </DropdownMenuItem>
        ) : (
            <DropdownMenuItem
                variant={'destructive'}
                disabled={remove.isPending}
                onClick={() => confirmDelete(key)}
            >
                Delete
            </DropdownMenuItem>
        )

    if (isLoading) return <Skeleton className={'rounded-tray h-48'} />

    return (
        <Card>
            <CardTable
                title={'Enrollment keys'}
                caption={'Enrollment keys'}
                rows={data?.items ?? []}
                rowKey={key => key.id}
                columns={columns(renderActions)}
                empty={
                    <span className={'text-muted-foreground'}>
                        No enrollment keys
                    </span>
                }
            />
        </Card>
    )
}

export default EnrollmentKeysCard

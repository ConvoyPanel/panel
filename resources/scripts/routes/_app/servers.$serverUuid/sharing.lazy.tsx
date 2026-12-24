import {
    removeSubuser,
    subuserQueries,
    useSubusers,
} from '@/features/subusers/api.ts'
import EditSubuserDialog from '@/features/subusers/components/EditSubuserDialog.tsx'
import ShareServerDialog from '@/features/subusers/components/ShareServerDialog.tsx'
import { type Subuser, permissionLabels } from '@/features/subusers/types.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { listSeparator } from '@/utils/list.ts'
import { i18n } from '@lingui/core'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconUsers } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Badge } from '@/components/ui/Badge.tsx'
import { Card } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import PageToolbar from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

/**
 * A grant is up to twenty permissions, and a row is one line. Two names and a count is what fits
 * and what answers "roughly how much can they do?"; the dialog is where the full list lives.
 */
const summarize = (subuser: Subuser): string => {
    if (subuser.permissions.length === 0) return t`No access yet`

    const [first, second, ...rest] = subuser.permissions

    const named = [first, second]
        .filter(Boolean)
        .map(permission => i18n._(permissionLabels[permission!]))
        .join(listSeparator())

    const count = rest.length

    return count > 0
        ? plural(count, {
              one: `${named} and # more`,
              other: `${named} and # more`,
          })
        : named
}

const Sharing = () => {
    const { serverUuid } = Route.useParams()
    const { data: subusers, isLoading } = useSubusers(serverUuid)
    const [editing, setEditing] = useState<Subuser | null>(null)
    const confirm = useConfirmationStore(state => state.confirm)

    const { mutate: remove } = useMutation({
        mutationFn: (subuser: Subuser) =>
            removeSubuser(serverUuid, subuser.uuid),
        onSuccess: async () => {
            toast.add({ title: t`Access removed`, type: 'success' })
            await queryClient.invalidateQueries({
                queryKey: subuserQueries.all(serverUuid),
            })
        },
        onError: e =>
            toast.add({
                title: t`Couldn't remove access`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    const confirmAndRemove = async (subuser: Subuser) => {
        const name = isolate(subuser.name)
        const { email } = subuser
        const confirmed = await confirm({
            title: t`Remove access`,
            description: t`${name} (${email}) loses access to this server immediately.`,
            confirmText: t`Remove`,
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) remove(subuser)
    }

    const columns: CardTableColumn<Subuser>[] = [
        {
            key: 'name',
            header: t`Person`,
            fill: true,
            cell: subuser => (
                <div className={'flex min-w-0 items-center gap-3'}>
                    <UserAvatar
                        name={subuser.name}
                        src={subuser.avatarUrl}
                        className={'size-8'}
                    />
                    <div className={'min-w-0'}>
                        <div className={'flex items-center gap-2'}>
                            <span className={'truncate font-medium'}>
                                {subuser.name}
                            </span>
                            {subuser.isPending && (
                                <Badge variant={'outline'}>
                                    <Trans>Invited</Trans>
                                </Badge>
                            )}
                        </div>
                        <p className={'text-muted-foreground truncate text-xs'}>
                            {subuser.email}
                        </p>
                    </div>
                </div>
            ),
        },
        {
            key: 'permissions',
            header: t`Can do`,
            cell: subuser => (
                <span className={'text-muted-foreground text-sm'}>
                    {summarize(subuser)}
                </span>
            ),
        },
        {
            key: 'actions',
            align: 'right',
            cell: subuser => (
                <Actions>
                    <DropdownMenuItem onClick={() => setEditing(subuser)}>
                        <Trans>Edit access</Trans>
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => confirmAndRemove(subuser)}
                    >
                        <Trans>Remove</Trans>
                    </DropdownMenuItem>
                </Actions>
            ),
        },
    ]

    return (
        <>
            <Heading>
                <Trans>Sharing</Trans>
            </Heading>
            <PageToolbar actions={<ShareServerDialog server={serverUuid} />} />
            {isLoading ? (
                <Skeleton className={'h-48'} />
            ) : (
                <Card>
                    <CardTable
                        caption={t`People this server is shared with`}
                        rows={subusers ?? []}
                        rowKey={subuser => subuser.uuid}
                        columns={columns}
                        empty={
                            <SimpleEmptyState
                                icon={IconUsers}
                                illustration={'people'}
                                title={t`Not shared`}
                                description={t`Share this server with someone.`}
                            />
                        }
                    />
                </Card>
            )}

            <EditSubuserDialog
                server={serverUuid}
                subuser={editing}
                close={() => setEditing(null)}
            />
        </>
    )
}

export const Route = createLazyFileRoute('/_app/servers/$serverUuid/sharing')({
    component: Sharing,
})

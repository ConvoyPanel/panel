import ServerNotices from '@/features/servers/components/client/Status/ServerNotices.tsx'
import {
    accessLevelOf,
    accessLevels,
} from '@/features/subusers/access-levels.ts'
import {
    removeSubuser,
    subuserQueries,
    useSubusers,
} from '@/features/subusers/api.ts'
import EditSubuserDialog from '@/features/subusers/components/EditSubuserDialog.tsx'
import ShareServerDialog from '@/features/subusers/components/ShareServerDialog.tsx'
import type { Subuser } from '@/features/subusers/types.ts'
import { isolate } from '@/utils/bidi.ts'
import { i18n } from '@lingui/core'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconUsers } from '@tabler/icons-react'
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

const describeAccess = (subuser: Subuser): string =>
    subuser.permissions.length === 0
        ? t`No access yet`
        : i18n._(accessLevels[accessLevelOf(subuser.permissions)].label)

const Sharing = () => {
    const { serverUuid } = Route.useParams()
    const { data: subusers, isLoading } = useSubusers(serverUuid)
    const [editing, setEditing] = useState<Subuser | null>(null)
    const confirm = useConfirmationStore(state => state.confirm)

    const confirmAndRemove = async (subuser: Subuser) => {
        const name = isolate(subuser.name)
        const { email } = subuser
        const confirmed = await confirm({
            title: t`Remove access`,
            description: t`${name} (${email}) loses access to this server immediately.`,
            confirmText: t`Remove`,
            confirmButton: { variant: 'destructive' },
            action: () => removeSubuser(serverUuid, subuser.uuid),
            actionError: t`Couldn't remove access`,
        })

        if (!confirmed) return

        toast.add({ title: t`Access removed`, type: 'success' })
        await queryClient.invalidateQueries({
            queryKey: subuserQueries.all(serverUuid),
        })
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
            className: 'text-muted-foreground text-sm whitespace-nowrap',
            cell: describeAccess,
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
            <PageToolbar actions={<ShareServerDialog server={serverUuid} />}>
                <ServerNotices />
            </PageToolbar>
            {isLoading ? (
                <Skeleton className={'h-48'} />
            ) : (
                <Card>
                    <CardTable
                        stackOnPhone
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

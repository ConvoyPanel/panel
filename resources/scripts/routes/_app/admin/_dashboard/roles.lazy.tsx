import { useUser } from '@/features/auth/api.ts'
import {
    deleteAdminRole,
    roleQueries,
    useAdminRoles,
} from '@/features/roles/api.ts'
import RoleFormDialog, {
    type RoleDialogTarget,
} from '@/features/roles/components/RoleFormDialog.tsx'
import {
    type AdminRole,
    adminPermissionLabels,
    roleDescription,
} from '@/features/roles/types.ts'
import useUrlSort from '@/hooks/use-url-sort.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { listSeparator } from '@/utils/list.ts'
import { i18n } from '@lingui/core'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Tag } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import { Card } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import PageToolbar from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

/** Two named permissions and a count. The dialog is where the full list lives. */
const summarize = (role: AdminRole): string => {
    if (role.isSuperadmin) return t`Everything`
    if (role.permissions.length === 0) return t`Nothing`

    const [first, second, ...rest] = role.permissions
    const named = [first, second]
        .filter(Boolean)
        .map(permission => i18n._(adminPermissionLabels[permission!]))
        .join(listSeparator())

    const count = rest.length

    return count > 0
        ? plural(count, {
              one: `${named} and # more`,
              other: `${named} and # more`,
          })
        : named
}

const Roles = () => {
    const { data: roles, isLoading } = useAdminRoles()
    const { sorting, setSorting } = useUrlSort()
    const { data: currentUser } = useUser()
    const [target, setTarget] = useState<RoleDialogTarget | null>(null)
    const confirm = useConfirmationStore(state => state.confirm)

    // Authoring a role is a full administrator's act: three of the permissions are each a path
    // back to full control. Assigning an existing one only needs `users.manage`.
    const canAuthor = currentUser?.isRootAdmin === true

    const { mutate: remove } = useMutation({
        mutationFn: (role: AdminRole) => deleteAdminRole(role.uuid),
        onSuccess: async () => {
            toast.add({ title: t`Role deleted`, type: 'success' })
            await queryClient.invalidateQueries({ queryKey: roleQueries.all() })
        },
        onError: e =>
            toast.add({
                title: t`Couldn't delete the role`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    // Delete is always offered and the dialog is where it is refused, with the reason attached --
    // the same shape the users list uses.
    const confirmAndDelete = async (role: AdminRole) => {
        const held = role.usersCount ?? 0
        const blocked = role.isSystem || held > 0
        const name = isolate(role.name)

        const confirmed = await confirm({
            title: role.isSystem
                ? t`${name} is built in`
                : held > 0
                  ? t`${name} is in use`
                  : t`Delete ${name}?`,
            description: role.isSystem
                ? t`A built-in role can't be deleted. Duplicate it if you need a variation.`
                : held > 0
                  ? plural(held, {
                        one: '# account still holds this role. Move it to another role first.',
                        other: '# accounts still hold this role. Move them to another role first.',
                    })
                  : t`Deleting this role can't be undone.`,
            confirmText: t`Delete`,
            cancelText: blocked ? t`Close` : t`Cancel`,
            confirmButton: { variant: 'destructive', disabled: blocked },
        })

        if (confirmed) remove(role)
    }

    const columns: CardTableColumn<AdminRole>[] = [
        {
            key: 'name',
            sortBy: role => role.name,
            header: t`Role`,
            cell: role => (
                <span className={'flex items-center gap-2 whitespace-nowrap'}>
                    <span className={'text-foreground font-medium'}>
                        <bdi>{role.name}</bdi>
                    </span>
                    {role.isSystem && (
                        <Tag>
                            <Trans>Built in</Trans>
                        </Tag>
                    )}
                </span>
            ),
        },
        {
            key: 'description',
            header: t`Description`,
            fill: true,
            // `max-w-0` lets the description truncate instead of widening
            // the table.
            className: 'text-muted-foreground max-w-0',
            cell: role => (
                <span
                    className={'block truncate'}
                    title={roleDescription(i18n, role) ?? undefined}
                >
                    {roleDescription(i18n, role)}
                </span>
            ),
        },
        {
            key: 'permissions',
            header: t`Grants`,
            className: 'text-muted-foreground whitespace-nowrap',
            cell: role => summarize(role),
        },
        {
            key: 'users',
            sortBy: role => role.usersCount ?? 0,
            header: t`Accounts`,
            align: 'right',
            className: 'text-muted-foreground tabular-nums',
            cell: role => role.usersCount ?? 0,
        },
        {
            key: 'actions',
            cell: role => (
                <Actions
                    disabledReason={
                        canAuthor
                            ? undefined
                            : t`Only a full administrator can change roles.`
                    }
                >
                    <DropdownMenuItem
                        onClick={() => setTarget({ mode: 'edit', role })}
                    >
                        <Trans>Edit</Trans>
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        onClick={() => setTarget({ mode: 'duplicate', role })}
                    >
                        <Trans>Duplicate</Trans>
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => confirmAndDelete(role)}
                    >
                        <Trans>Delete</Trans>
                    </DropdownMenuItem>
                </Actions>
            ),
        },
    ]

    const addButton = canAuthor ? (
        <Button onClick={() => setTarget({ mode: 'new' })}>
            <IconPlus className={'size-4'} />
            <Trans>Add role</Trans>
        </Button>
    ) : null

    const dialog = (
        <RoleFormDialog target={target} close={() => setTarget(null)} />
    )

    // No roles at all: the empty state is the page (Empty board). The
    // built-in roles make this rare.
    if (roles && roles.length === 0) {
        return (
            <>
                <SimpleEmptyState
                    page
                    illustration={'shield'}
                    title={t`No roles`}
                    description={
                        canAuthor
                            ? t`Add a role to give an account admin access.`
                            : undefined
                    }
                    action={addButton ?? undefined}
                />
                {dialog}
            </>
        )
    }

    return (
        <>
            <Heading>
                <Trans>Roles</Trans>
            </Heading>
            {addButton && <PageToolbar actions={addButton} />}
            {isLoading || !roles ? (
                <Skeleton className={'rounded-tray h-64'} />
            ) : (
                <Card>
                    <CardTable
                        caption={t`Admin roles`}
                        rows={roles}
                        rowKey={role => role.uuid}
                        columns={columns}
                        sorting={sorting}
                        setSorting={setSorting}
                    />
                </Card>
            )}
            {dialog}
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/roles')({
    component: Roles,
})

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
} from '@/features/roles/types.ts'
import { isolate } from '@/utils/bidi.ts'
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

const countOf = (count: number, noun: string) =>
    `${count} ${noun}${count === 1 ? '' : 's'}`

/** Two named permissions and a count. The dialog is where the full list lives. */
const summarize = (role: AdminRole): string => {
    if (role.isSuperadmin) return 'Everything'
    if (role.permissions.length === 0) return 'Nothing'

    const [first, second, ...rest] = role.permissions
    const named = [first, second]
        .filter(Boolean)
        .map(permission => adminPermissionLabels[permission!])
        .join(', ')

    return rest.length > 0 ? `${named} and ${rest.length} more` : named
}

const Roles = () => {
    const { data: roles, isLoading } = useAdminRoles()
    const { data: currentUser } = useUser()
    const [target, setTarget] = useState<RoleDialogTarget | null>(null)
    const confirm = useConfirmationStore(state => state.confirm)

    // Authoring a role is a full administrator's act: three of the permissions are each a path
    // back to full control. Assigning an existing one only needs `users.manage`.
    const canAuthor = currentUser?.isRootAdmin === true

    const { mutate: remove } = useMutation({
        mutationFn: (role: AdminRole) => deleteAdminRole(role.uuid),
        onSuccess: async () => {
            toast.add({ title: 'Role deleted', type: 'success' })
            await queryClient.invalidateQueries({ queryKey: roleQueries.all() })
        },
        onError: () =>
            toast.add({ title: "Couldn't delete the role", type: 'error' }),
    })

    // Delete is always offered and the dialog is where it is refused, with the reason attached --
    // the same shape the users list uses.
    const confirmAndDelete = async (role: AdminRole) => {
        const held = role.usersCount ?? 0
        const blocked = role.isSystem || held > 0

        const confirmed = await confirm({
            title: role.isSystem
                ? `${isolate(role.name)} is built in`
                : held > 0
                  ? `${isolate(role.name)} is in use`
                  : `Delete ${isolate(role.name)}?`,
            description: role.isSystem
                ? "A built-in role can't be deleted. Duplicate it if you need a variation."
                : held > 0
                  ? `${countOf(held, 'account')} still ${held === 1 ? 'holds' : 'hold'} this role. Move ${held === 1 ? 'it' : 'them'} to another role first.`
                  : "Deleting this role can't be undone.",
            confirmText: 'Delete',
            cancelText: blocked ? 'Close' : 'Cancel',
            confirmButton: { variant: 'destructive', disabled: blocked },
        })

        if (confirmed) remove(role)
    }

    const columns: CardTableColumn<AdminRole>[] = [
        {
            key: 'name',
            header: 'Role',
            cell: role => (
                <span className={'flex items-center gap-2 whitespace-nowrap'}>
                    <span className={'text-foreground font-medium'}>
                        <bdi>{role.name}</bdi>
                    </span>
                    {role.isSystem && <Tag>Built in</Tag>}
                </span>
            ),
        },
        {
            key: 'description',
            header: 'Description',
            fill: true,
            // `max-w-0` lets the description truncate instead of widening
            // the table.
            className: 'text-muted-foreground max-w-0',
            cell: role => (
                <span
                    className={'block truncate'}
                    title={role.description ?? undefined}
                >
                    {role.description}
                </span>
            ),
        },
        {
            key: 'permissions',
            header: 'Grants',
            className: 'text-muted-foreground whitespace-nowrap',
            cell: role => summarize(role),
        },
        {
            key: 'users',
            header: 'Accounts',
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
                            : 'Only a full administrator can change roles.'
                    }
                >
                    <DropdownMenuItem
                        onClick={() => setTarget({ mode: 'edit', role })}
                    >
                        Edit
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        onClick={() => setTarget({ mode: 'duplicate', role })}
                    >
                        Duplicate
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => confirmAndDelete(role)}
                    >
                        Delete
                    </DropdownMenuItem>
                </Actions>
            ),
        },
    ]

    const addButton = canAuthor ? (
        <Button onClick={() => setTarget({ mode: 'new' })}>
            <IconPlus className={'size-4'} />
            Add role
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
                    title={'No roles'}
                    description={
                        canAuthor
                            ? 'Add a role to give an account admin access.'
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
            <Heading>Roles</Heading>
            {addButton && <PageToolbar actions={addButton} />}
            {isLoading || !roles ? (
                <Skeleton className={'rounded-tray h-64'} />
            ) : (
                <Card>
                    <CardTable
                        caption={'Admin roles'}
                        rows={roles}
                        rowKey={role => role.uuid}
                        columns={columns}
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

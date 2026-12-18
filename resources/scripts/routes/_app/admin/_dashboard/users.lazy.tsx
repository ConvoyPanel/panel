import { useUser as useCurrentUser } from '@/features/auth/api.ts'
import { useUsers, userQueries } from '@/features/users/api.ts'
import UserFormDialog from '@/features/users/components/UserFormDialog.tsx'
import useUserDeletion from '@/features/users/hooks/use-user-deletion.ts'
import { canManageUser } from '@/features/users/reach.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import type { AdminUser } from '@/types/admin/user.ts'
import type { DataTableFilterField } from '@/types/data-table.ts'
import { IconPlus } from '@tabler/icons-react'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { format } from 'date-fns'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import { Tag } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import { Heading } from '@/components/ui/Typography'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

const countOf = (count: number, noun: string) =>
    `${count} ${noun}${count === 1 ? '' : 's'}`

/**
 * A guest exists only because a customer shared a server with an address that
 * had no account. It is never somebody the provider provisioned, so it carries
 * a tag beside its name and has its own segment.
 */
const TYPE_FILTER: DataTableFilterField<AdminUser> = {
    id: 'type',
    label: 'Account',
    variant: 'segmented',
    options: [
        { label: 'Customers', value: 'standard' },
        { label: 'Guests', value: 'guest' },
    ],
}

/** The account's picture beside its name, the user's mark (Servers board, Owner). */
const UserName = ({ user }: { user: AdminUser }) => (
    <span className='flex min-w-0 items-center gap-2.5'>
        <UserAvatar
            name={user.name}
            src={user.avatarUrl}
            className='size-6 text-[11px]'
        />
        <Link
            className='text-foreground truncate font-medium underline-offset-4 hover:underline'
            to='/admin/users/$userId'
            params={{ userId: String(user.id) }}
        >
            <bdi>{user.name}</bdi>
        </Link>
        {user.type === 'guest' && <Tag>Guest</Tag>}
        {user.suspendedAt && <Tag>Suspended</Tag>}
    </span>
)

const RoleName = ({ user }: { user: AdminUser }) =>
    user.adminRole ? (
        <span>
            <bdi>{user.adminRole.name}</bdi>
        </span>
    ) : (
        <span className='text-faint'>None</span>
    )

const UsersIndex = () => {
    const { data: currentUser } = useCurrentUser()
    const [editing, setEditing] = useState<AdminUser | 'new' | null>(null)

    const { queryParams, tableProps } = useDataTable()
    const { data, isPlaceholderData, isError, refetch } = useUsers(queryParams)

    // The list is sorted and paged server-side and a delete changes the counts
    // on rows this page cannot see, so this refetches rather than patching the
    // cached page in place.
    const refresh = () =>
        queryClient.invalidateQueries({ queryKey: userQueries.all() })

    // Shared with the detail page's header, so the two cannot refuse differently.
    const { confirmAndDelete } = useUserDeletion()

    const renderActions = (user: AdminUser) => (
        <>
            <DropdownMenuItem asChild>
                <Link
                    to='/admin/users/$userId'
                    params={{ userId: String(user.id) }}
                >
                    Open
                </Link>
            </DropdownMenuItem>
            {/* An account whose role reaches further than the admin's own can
                be opened, not changed (App\Policies\UserPolicy). */}
            {canManageUser(currentUser, user) && (
                <>
                    <DropdownMenuItem onClick={() => setEditing(user)}>
                        Edit
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => confirmAndDelete(user)}
                    >
                        Delete
                    </DropdownMenuItem>
                </>
            )}
        </>
    )

    const columns: ColumnDef<AdminUser>[] = [
        {
            accessorKey: 'name',
            enableHiding: false,
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={'Name'} />
            ),
            meta: { skeletonWidth: '8rem' },
            cell: ({ row }) => <UserName user={row.original} />,
        },
        {
            accessorKey: 'email',
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={'Email'} />
            ),
            meta: { skeletonWidth: '12rem' },
            cell: ({ row }) => (
                <span className='text-muted-foreground'>
                    {row.original.email}
                </span>
            ),
        },
        {
            id: 'isRootAdmin',
            accessorKey: 'isRootAdmin',
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={'Role'} />
            ),
            meta: { skeletonWidth: '6rem' },
            cell: ({ row }) => (
                <span className='text-muted-foreground'>
                    <RoleName user={row.original} />
                </span>
            ),
        },
        {
            id: 'serversCount',
            accessorKey: 'serversCount',
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={'Servers'} />
            ),
            meta: { skeletonWidth: '2rem' },
            cell: ({ cell }) => (
                <span className='text-muted-foreground tabular-nums'>
                    {cell.getValue<number>() ?? 0}
                </span>
            ),
        },
        {
            id: 'createdAt',
            accessorKey: 'createdAt',
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={'Created'} />
            ),
            meta: { skeletonWidth: '6rem' },
            cell: ({ cell }) => {
                const value = cell.getValue<string | null>()

                return value ? (
                    <span className='text-muted-foreground whitespace-nowrap tabular-nums'>
                        {format(new Date(value), 'PP')}
                    </span>
                ) : null
            },
        },
        // The type column is filtered on but not shown: a guest says so with
        // a tag beside its name, and a customer is the default.
        {
            id: 'type',
            accessorKey: 'type',
            enableHiding: false,
        },
        actionsColumn<AdminUser>(({ row }) => renderActions(row.original)),
    ]

    const addButton = (
        <Button onClick={() => setEditing('new')}>
            <IconPlus className={'size-4'} />
            Add user
        </Button>
    )

    const isUnfiltered =
        !tableProps.query && tableProps.columnFilters.length === 0

    const dialog = (
        <UserFormDialog
            user={editing}
            currentUserId={currentUser?.id}
            close={() => setEditing(null)}
            refresh={refresh}
        />
    )

    // No users at all: the empty state is the page (Empty board).
    if (data && data.pagination.total === 0 && isUnfiltered) {
        return (
            <>
                <SimpleEmptyState
                    page
                    illustration={'people'}
                    title='No users'
                    description='Add a user to give them access to the panel.'
                    action={addButton}
                />
                {dialog}
            </>
        )
    }

    return (
        <>
            <Heading>Users</Heading>
            <DataTable
                paginated
                searchable
                searchPlaceholder='Search users'
                toolbar
                data={data}
                columns={columns}
                filterFields={[TYPE_FILTER]}
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                rightActions={addButton}
                mobileRow={row => {
                    const user = row.original

                    return (
                        <div
                            role='listitem'
                            className='flex items-center gap-3 py-3 pr-2 pl-4'
                        >
                            <div className='flex min-w-0 flex-1 flex-col gap-1'>
                                <UserName user={user} />
                                <span className='text-hint text-muted-foreground truncate pl-[34px]'>
                                    {user.email}
                                </span>
                                <span className='text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1 pl-[34px]'>
                                    {/* "None" means nothing without its
                                        column label, so a phone row leaves
                                        it out. */}
                                    {user.adminRole && (
                                        <span>
                                            <bdi>{user.adminRole.name}</bdi>
                                        </span>
                                    )}
                                    <span className='tabular-nums'>
                                        {countOf(
                                            user.serversCount ?? 0,
                                            'server'
                                        )}
                                    </span>
                                </span>
                            </div>
                            <Actions>{renderActions(user)}</Actions>
                        </div>
                    )
                }}
                {...tableProps}
                columnVisibility={{
                    ...tableProps.columnVisibility,
                    type: false,
                }}
            />
            {dialog}
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/users')({
    component: UsersIndex,
})

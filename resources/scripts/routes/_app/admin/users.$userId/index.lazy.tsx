import { useUser } from '@/features/users/api.ts'
import { userQueries } from '@/features/users/api.ts'
import AccountCard from '@/features/users/components/Overview/AccountCard.tsx'
import UserActivityCard from '@/features/users/components/Overview/UserActivityCard.tsx'
import UserResourceCards from '@/features/users/components/Overview/UserResourceCards.tsx'
import UserServersCard from '@/features/users/components/Overview/UserServersCard.tsx'
import UserFormDialog from '@/features/users/components/UserFormDialog.tsx'
import useUserDeletion from '@/features/users/hooks/use-user-deletion.ts'
import { createLazyFileRoute, useNavigate } from '@tanstack/react-router'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import { Tag } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { PageToolbar } from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { Heading } from '@/components/ui/Typography'

const UserOverview = () => {
    const { userId } = Route.useParams()
    const numericUserId = Number(userId)
    const navigate = useNavigate()
    const [editing, setEditing] = useState(false)

    const { data: user } = useUser(numericUserId)
    const { confirmAndDelete, currentUserId } = useUserDeletion({
        // The page this was started from is about to 404, so leave for the list.
        onDeleted: () => void navigate({ to: '/admin/users' }),
    })

    return (
        <>
            {/* The name, then the identity line under it: the email and the
                account's tags (Node board). */}
            {user ? (
                <div className={'flex min-w-0 flex-col gap-1.5'}>
                    <Heading className={'break-words'}>{user.name}</Heading>
                    <div
                        className={
                            'text-muted-foreground flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1'
                        }
                    >
                        <span className={'min-w-0 break-all'}>
                            {user.email}
                        </span>
                        {(user.adminRole || user.type === 'guest') && (
                            <span className={'flex flex-wrap gap-1'}>
                                {user.type === 'guest' && <Tag>Guest</Tag>}
                                {user.adminRole && (
                                    <Tag>{user.adminRole.name}</Tag>
                                )}
                            </span>
                        )}
                    </div>
                </div>
            ) : (
                <div className={'flex flex-col gap-1.5'}>
                    <Skeleton className={'h-8 w-48'} />
                    <Skeleton className={'h-5 w-72'} />
                </div>
            )}

            <PageToolbar
                actions={
                    <>
                        <Button
                            variant={'destructiveOutline'}
                            disabled={!user}
                            onClick={() => user && confirmAndDelete(user)}
                        >
                            Delete
                        </Button>
                        <Button
                            disabled={!user}
                            onClick={() => setEditing(true)}
                        >
                            Edit user
                        </Button>
                    </>
                }
            />

            <div
                className={
                    'grid grid-cols-1 items-start gap-5 @4xl:grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)]'
                }
            >
                <div className={'flex min-w-0 flex-col gap-5'}>
                    <UserResourceCards resources={user?.resources} />
                    <UserServersCard
                        userId={numericUserId}
                        resources={user?.resources}
                    />
                    <UserActivityCard userId={numericUserId} />
                </div>
                <AccountCard user={user} />
            </div>

            <UserFormDialog
                user={editing && user ? user : null}
                currentUserId={currentUserId}
                close={() => setEditing(false)}
                refresh={() =>
                    queryClient.invalidateQueries({
                        queryKey: userQueries.all(),
                    })
                }
            />
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/users/$userId/')({
    component: UserOverview,
})

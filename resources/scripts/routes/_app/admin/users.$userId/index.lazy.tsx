import { useUser as useCurrentUser } from '@/features/auth/api.ts'
import {
    getSignInLink,
    setUserSuspended,
    useUser,
    userQueries,
} from '@/features/users/api.ts'
import AccountCard from '@/features/users/components/Overview/AccountCard.tsx'
import InviteNotice from '@/features/users/components/Overview/InviteNotice.tsx'
import UserActivityCard from '@/features/users/components/Overview/UserActivityCard.tsx'
import UserResourceCards from '@/features/users/components/Overview/UserResourceCards.tsx'
import UserServersCard from '@/features/users/components/Overview/UserServersCard.tsx'
import UserFormDialog from '@/features/users/components/UserFormDialog.tsx'
import useUserDeletion from '@/features/users/hooks/use-user-deletion.ts'
import { canManageUser } from '@/features/users/reach.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { listSeparator } from '@/utils/list.ts'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { createLazyFileRoute, useNavigate } from '@tanstack/react-router'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Tag } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { PageToolbar } from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const UserOverview = () => {
    const { t } = useLingui()
    const { userId } = Route.useParams()
    const numericUserId = Number(userId)
    const navigate = useNavigate()
    const [editing, setEditing] = useState(false)

    const { data: user } = useUser(numericUserId)
    const { confirmAndDelete, currentUserId } = useUserDeletion({
        // The page this was started from is about to 404, so leave for the list.
        onDeleted: () => void navigate({ to: '/admin/users' }),
    })
    const confirm = useConfirmationStore(store => store.confirm)
    const { data: me } = useCurrentUser()

    // Mirrors App\Policies\UserPolicy: an account whose role reaches further
    // than the admin's own can be looked at, not changed.
    const canManage = !!user && canManageUser(me, user)

    // A guest isn't a customer, so the API won't sign in as one.
    const canSignInAs =
        canManage &&
        user.type !== 'guest' &&
        !user.suspendedAt &&
        user.id !== currentUserId &&
        (me?.adminPermissions?.includes('users.impersonate') ?? false)

    const canSuspend = canManage && user.id !== currentUserId

    const toggleSuspension = async () => {
        if (!user) return

        const suspending = !user.suspendedAt
        const servers = user.serversCount
        const name = isolate(user.name)

        const confirmed = await confirm({
            title: suspending ? t`Suspend ${name}?` : t`Unsuspend ${name}?`,
            description: suspending
                ? servers === 0
                    ? t`They're signed out and can't sign in or use their API keys.`
                    : t`${plural(servers, {
                          one: "They're signed out and can't sign in or use their API keys. Their server is suspended and stopped.",
                          other: "They're signed out and can't sign in or use their API keys. Their # servers are suspended and stopped.",
                      })}`
                : t`They can sign in again. Servers suspended with the account are unsuspended and started.`,
            confirmText: suspending ? t`Suspend` : t`Unsuspend`,
            ...(suspending
                ? { confirmButton: { variant: 'destructive' } }
                : {}),
        })
        if (!confirmed) return

        try {
            const { failedServers } = await setUserSuspended(
                user.id,
                suspending
            )
            await queryClient.invalidateQueries({ queryKey: userQueries.all() })
            await queryClient.invalidateQueries({
                queryKey: ['admin', 'servers'],
            })

            const count = failedServers.length

            if (count > 0) {
                const names = failedServers
                    .map(server => isolate(server.name))
                    .join(listSeparator())

                toast.add({
                    title: suspending
                        ? t`Suspended, but not every server`
                        : t`Unsuspended, but not every server`,
                    description: t`${plural(count, {
                        one: `${names}: the node didn't answer. Try again, or change it from the server page.`,
                        other: `${names}: the node didn't answer. Try again, or change them from the server page.`,
                    })}`,
                    type: 'error',
                })

                return
            }

            toast.add({
                title: suspending ? t`User suspended` : t`User unsuspended`,
                type: 'success',
            })
        } catch (e) {
            toast.add({
                title: suspending
                    ? t`Couldn't suspend the user`
                    : t`Couldn't unsuspend the user`,
                description: getApiErrorReason(e),
                type: 'error',
            })
        }
    }

    const signInAs = async () => {
        if (!user) return

        const name = isolate(user.name)
        const confirmed = await confirm({
            title: t`Sign in as ${name}?`,
            description: t`You'll be signed out of your own account.`,
            confirmText: t`Sign in`,
        })
        if (!confirmed) return

        try {
            window.location.assign(await getSignInLink(user.id))
        } catch (e) {
            toast.add({
                title: t`Couldn't sign in as the user`,
                description: getApiErrorReason(e),
                type: 'error',
            })
        }
    }

    return (
        <>
            {/* The name, then the identity line under it: the email and the
                account's tags (Node board). */}
            {user ? (
                <div className={'flex min-w-0 flex-col gap-1.5'}>
                    <Heading className={'break-words'}>
                        <bdi>{user.name}</bdi>
                    </Heading>
                    <div
                        className={
                            'text-muted-foreground flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1'
                        }
                    >
                        <span className={'min-w-0 break-all'}>
                            {user.email}
                        </span>
                        {(user.adminRole ||
                            user.type === 'guest' ||
                            user.suspendedAt) && (
                            <span className={'flex flex-wrap gap-1'}>
                                {user.suspendedAt && (
                                    <Tag>
                                        <Trans>Suspended</Trans>
                                    </Tag>
                                )}
                                {user.type === 'guest' && (
                                    <Tag>
                                        <Trans>Guest</Trans>
                                    </Tag>
                                )}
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
                        {canManage && (
                            <Button
                                variant={'destructiveOutline'}
                                onClick={() => confirmAndDelete(user)}
                            >
                                <Trans>Delete</Trans>
                            </Button>
                        )}
                        {canSuspend && (
                            <Button
                                variant={
                                    user.suspendedAt
                                        ? 'outline'
                                        : 'destructiveOutline'
                                }
                                onClick={toggleSuspension}
                            >
                                {user.suspendedAt ? t`Unsuspend` : t`Suspend`}
                            </Button>
                        )}
                        {canSignInAs && (
                            <Button variant={'outline'} onClick={signInAs}>
                                <Trans>Sign in as</Trans>
                            </Button>
                        )}
                        {canManage && (
                            <Button onClick={() => setEditing(true)}>
                                <Trans>Edit user</Trans>
                            </Button>
                        )}
                    </>
                }
            />

            {user && <InviteNotice user={user} />}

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

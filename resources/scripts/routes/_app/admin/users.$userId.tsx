import { preloadUser, useUser } from '@/features/users/api.ts'
import useTitle from '@/hooks/use-title.ts'
import { processAxiosError, requireNumericIds } from '@/utils/http.ts'
import { msg } from '@lingui/core/macro'
import {
    IconHistory,
    IconKey,
    IconLayoutGrid,
    IconServer,
    IconShieldLock,
} from '@tabler/icons-react'
import { Outlet, createFileRoute } from '@tanstack/react-router'

import AppLayout from '@/components/layouts/AppLayout.tsx'

import { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

const UserLayout = () => {
    const { userId } = Route.useParams()
    const { data: user } = useUser(Number(userId))
    useTitle(user?.name)

    const nav: SidebarNav = {
        key: `admin-user:${userId}`,
        back: { label: msg`Users`, to: '/admin/users' },
        context: {
            title: user?.name ?? msg`User`,
            subtitle: user?.email,
            mark: (
                <UserAvatar
                    name={user?.name}
                    src={user?.avatarUrl}
                    className={'size-8 text-sm'}
                />
            ),
            to: `/admin/users/${userId}`,
        },
        groups: [
            {
                items: [
                    {
                        icon: IconLayoutGrid,
                        label: msg`Overview`,
                        path: `/admin/users/${userId}`,
                        activeOptions: {
                            exact: true,
                        },
                    },
                    {
                        icon: IconServer,
                        label: msg`Servers`,
                        path: `/admin/users/${userId}/servers`,
                    },
                ],
            },
            {
                label: msg`Access`,
                items: [
                    {
                        icon: IconShieldLock,
                        label: msg`Security`,
                        path: `/admin/users/${userId}/security`,
                    },
                    {
                        icon: IconKey,
                        label: msg`API keys`,
                        path: `/admin/users/${userId}/api-keys`,
                    },
                ],
            },
            {
                label: msg`History`,
                items: [
                    {
                        icon: IconHistory,
                        label: msg`Activity`,
                        path: `/admin/users/${userId}/activity`,
                    },
                ],
            },
        ],
    }

    return (
        <AppLayout routes={nav}>
            <Outlet />
        </AppLayout>
    )
}

export const Route = createFileRoute('/_app/admin/users/$userId')({
    beforeLoad: ({ params }) => requireNumericIds(params.userId),
    loader: ({ params: { userId } }) =>
        preloadUser(Number(userId)).catch(processAxiosError),
    component: UserLayout,
    staticData: {
        // Names the section, not the row: the breadcrumb then reads "Users > Overview", and the
        // account's own name is already the sidebar's context header.
        title: msg`Users`,
        permission: 'users.read',
    },
})

import useTitle from '@/hooks/use-title.ts'
import {
    IconAdjustmentsHorizontal,
    IconAnchor,
    IconChartBar,
    IconGauge,
    IconKey,
    IconMail,
    IconRefresh,
    IconUserCog,
    IconUsersGroup,
} from '@tabler/icons-react'
import { Outlet, createFileRoute } from '@tanstack/react-router'

import AppLayout from '@/components/layouts/AppLayout.tsx'

import { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'

// One route per section, drilled in from the admin console. Only add an item
// here once its route file exists — a nav that points at nothing is how the
// client server tabs ended up declared-but-missing.
const nav: SidebarNav = {
    key: 'admin-settings',
    back: { label: 'Admin', to: '/admin' },
    context: {
        title: 'Settings',
        icon: IconAdjustmentsHorizontal,
        to: '/admin/settings',
    },
    groups: [
        {
            items: [
                {
                    icon: IconGauge,
                    label: 'Bandwidth',
                    path: '/admin/settings/bandwidth',
                },
                {
                    icon: IconAnchor,
                    label: 'Anchor',
                    path: '/admin/settings/anchor',
                },
                {
                    icon: IconUserCog,
                    label: 'Accounts',
                    path: '/admin/settings/account',
                },
                {
                    icon: IconUsersGroup,
                    label: 'Sharing',
                    path: '/admin/settings/permissions',
                },
                {
                    icon: IconKey,
                    label: 'Single sign-on',
                    path: '/admin/settings/sign-in',
                },
                {
                    icon: IconMail,
                    label: 'Mail',
                    path: '/admin/settings/mail',
                },
                {
                    icon: IconRefresh,
                    label: 'Updates',
                    path: '/admin/settings/updates',
                },
                {
                    icon: IconChartBar,
                    label: 'Telemetry',
                    path: '/admin/settings/telemetry',
                },
            ],
        },
    ],
}

const SettingsLayout = () => {
    useTitle('Settings')

    return (
        <AppLayout routes={nav}>
            <Outlet />
        </AppLayout>
    )
}

export const Route = createFileRoute('/_app/admin/settings')({
    component: SettingsLayout,
    staticData: {
        title: 'Settings',
    },
})
